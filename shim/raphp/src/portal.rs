//! The desktop's FileChooser portal, over D-Bus (plan P3.12b, `docs/protocol/dialogs.md`).
//!
//! Our own small client on zbus, not rfd (F64): rfd starts `zenity` when the portal fails, reports a failure as a
//! cancel, can spin when the bus goes away, and exports a Wayland parent from a thread with raw pointers. Here:
//! - one thread per dialog, which waits for the portal's answer, so the UI thread never waits;
//! - the three ends are told apart: chosen, cancelled (portal response 1), failed (response 2, or any error);
//! - PHP can end a dialog early: the thread is woken through a channel and closes the portal request;
//! - nothing is ever started: only a `unix:` session bus address is used (zbus would run the program of a
//!   `unixexec:` one), and there is no fallback to another dialog program;
//! - the parent window's identifier is made by the UI thread (`window.rs`) and handed over as text;
//! - the answer is taken only from the portal (P8.4): any client of the session bus can send a `Response` signal to
//!   us, so the portal's unique name is looked up first and the match rule takes signals from it only (zbus applies
//!   the rule to what it delivers, not only the bus: P8.4 mutation testing showed the rule alone holds), at a path
//!   made with a random token.
//!
//! The FileChooser interface: <https://flatpak.github.io/xdg-desktop-portal/docs/doc-org.freedesktop.portal.FileChooser.html>.

use std::collections::HashMap;

use futures_lite::StreamExt;
use futures_lite::future;
use zbus::names::{BusName, OwnedUniqueName};
use zbus::zvariant::{OwnedObjectPath, OwnedValue, Value};
use zbus::{Connection, MatchRule, MessageStream};

use crate::dialog::{DialogKind, DialogOutcome, DialogRequest};

const DESTINATION: &str = "org.freedesktop.portal.Desktop";
const OBJECT: &str = "/org/freedesktop/portal/desktop";
const FILE_CHOOSER: &str = "org.freedesktop.portal.FileChooser";
const REQUEST: &str = "org.freedesktop.portal.Request";

/// One dialog for the portal thread.
pub(crate) struct PortalJob {
    pub id: u64,
    /// A `unix:` D-Bus address, already checked by [`session_address`].
    pub address: String,
    /// `x11:<hex>`, `wayland:<handle>`, or empty for no parent.
    pub parent: String,
    pub request: DialogRequest,
    /// Woken (or closed) when PHP ends the dialog early, or the UI ends.
    pub stop: async_channel::Receiver<()>,
}

/// Where the session bus is, from the environment, as libdbus and zbus read it. Only a `unix:` transport is
/// accepted: every other kind (`unixexec:`, `tcp:`, `autolaunch:`, `launchd:`) is refused, so that a dialog can
/// never start a program or leave the machine.
pub(crate) fn session_address(
    bus_address: Option<&str>,
    runtime_dir: Option<&str>,
) -> Result<String, String> {
    let address = match bus_address {
        Some(text) if !text.is_empty() => text.to_owned(),
        _ => match runtime_dir {
            Some(dir) if dir.starts_with('/') => format!("unix:path={dir}/bus"),
            _ => {
                return Err(
                    "no session bus: neither DBUS_SESSION_BUS_ADDRESS nor XDG_RUNTIME_DIR is set"
                        .to_owned(),
                );
            }
        },
    };

    // A list of addresses is tried in order by D-Bus clients; the first is the one used here.
    let first = address.split(';').next().unwrap_or_default();
    if !first.starts_with("unix:") {
        let transport = first.split(':').next().unwrap_or_default();
        return Err(format!(
            "the session bus address is not a unix socket (\"{}:\"), and no other kind is used",
            transport.chars().take(32).collect::<String>()
        ));
    }

    Ok(first.to_owned())
}

/// Shows the dialog and waits for it to end. `None` when it was stopped early: then whoever stopped it reports.
///
/// Two phases. Asking for the dialog (connect, listen, call) is not interrupted, because a call cut short could
/// still open a dialog nobody would close; it is short unless the portal is slow to start. Waiting for the answer
/// is raced against the stop, and a stop then closes the request, which closes the dialog.
pub(crate) fn run(job: &PortalJob) -> Option<DialogOutcome> {
    zbus::block_on(async {
        let opened = match open(job).await {
            Ok(opened) => opened,
            Err(reason) => return Some(DialogOutcome::Failed(reason)),
        };

        // A stop that came while the dialog was being asked for is already there, and wins at once. (When an answer
        // and a stop are both ready the answer is taken, and dropped: whoever stopped the dialog has reported it.)
        let mut answers = opened.answers;
        let answer = future::or(async { Some(answers.next().await) }, async {
            // A message or the sender dropped: both mean stop.
            let _ = job.stop.recv().await;
            None
        })
        .await;

        let Some(message) = answer else {
            close(&opened.connection, &opened.handle).await;
            return None;
        };

        Some(read_answer(message).unwrap_or_else(DialogOutcome::Failed))
    })
}

struct Opened {
    connection: Connection,
    handle: OwnedObjectPath,
    answers: MessageStream,
}

/// Connects, listens for the answer and asks for the dialog.
async fn open(job: &PortalJob) -> Result<Opened, String> {
    let connection = zbus::connection::Builder::address(job.address.as_str())
        .map_err(|error| format!("the session bus address is not valid: {error}"))?
        .build()
        .await
        .map_err(|error| format!("cannot connect to the session bus: {error}"))?;

    // Who the portal is: an answer from anyone else is not taken (P8.4).
    let portal = zbus::fdo::DBusProxy::new(&connection)
        .await
        .map_err(|error| format!("cannot ask the session bus: {error}"))?
        .get_name_owner(BusName::try_from(DESTINATION).map_err(|error| error.to_string())?)
        .await
        .map_err(|error| format!("the file chooser portal is not running: {error}"))?;

    // Listen for the answer before asking, at the path the request will have, so that it cannot be missed.
    let token = format!("raphp_{}_{}", random_hex(), job.id);
    let expected = request_path(&connection, &token)?;
    let mut answers = listen(&connection, &expected, &portal).await?;

    let (method, options) = options(&job.request, &token);
    let reply = connection
        .call_method(
            Some(DESTINATION),
            OBJECT,
            Some(FILE_CHOOSER),
            method,
            &(job.parent.as_str(), job.request.title.as_str(), options),
        )
        .await
        .map_err(|error| format!("the file chooser portal refused the dialog: {error}"))?;
    let handle: OwnedObjectPath = reply
        .body()
        .deserialize()
        .map_err(|error| format!("the file chooser portal answered oddly: {error}"))?;

    // A portal older than version 0.9 does not use the token: listen where it says the request is.
    if handle.as_str() != expected {
        answers = listen(&connection, handle.as_str(), &portal).await?;
    }

    Ok(Opened {
        connection,
        handle,
        answers,
    })
}

/// Ends the request, which closes its dialog; the portal then sends no answer. A failure is ignored: the dialog
/// may already be gone.
async fn close(connection: &Connection, handle: &OwnedObjectPath) {
    let _ = connection
        .call_method(
            Some(DESTINATION),
            handle.as_str(),
            Some(REQUEST),
            "Close",
            &(),
        )
        .await;
}

fn read_answer(message: Option<zbus::Result<zbus::Message>>) -> Result<DialogOutcome, String> {
    let message = message
        .ok_or_else(|| "the session bus connection ended before the dialog did".to_owned())?
        .map_err(|error| format!("the answer could not be read: {error}"))?;
    let (code, results): (u32, HashMap<String, OwnedValue>) = message
        .body()
        .deserialize()
        .map_err(|error| format!("the portal's answer could not be read: {error}"))?;

    outcome(code, &results)
}

/// The object path the portal will give the request: `/org/freedesktop/portal/desktop/request/SENDER/TOKEN`, where
/// SENDER is our unique bus name without its colon and with `_` for each dot.
fn request_path(connection: &Connection, token: &str) -> Result<String, String> {
    let name = connection
        .unique_name()
        .ok_or_else(|| "the session bus gave no name".to_owned())?;
    let sender = name.as_str().trim_start_matches(':').replace('.', "_");

    Ok(format!("{OBJECT}/request/{sender}/{token}"))
}

async fn listen(
    connection: &Connection,
    path: &str,
    portal: &OwnedUniqueName,
) -> Result<MessageStream, String> {
    let rule = MatchRule::builder()
        .msg_type(zbus::message::Type::Signal)
        .sender(portal.as_str())
        .and_then(|builder| builder.interface(REQUEST))
        .and_then(|builder| builder.member("Response"))
        .and_then(|builder| builder.path(path.to_owned()))
        .map_err(|error| format!("cannot listen for the answer: {error}"))?
        .build();

    MessageStream::for_match_rule(rule, connection, Some(4))
        .await
        .map_err(|error| format!("cannot listen for the answer: {error}"))
}

/// 16 random hexadecimal digits for a request's token (from the kernel; the hasher's random keys if that fails).
fn random_hex() -> String {
    use std::io::Read;

    let mut bytes = [0u8; 8];
    let read =
        std::fs::File::open("/dev/urandom").and_then(|mut source| source.read_exact(&mut bytes));
    if read.is_err() {
        use std::hash::{BuildHasher, Hasher};
        let value = std::collections::hash_map::RandomState::new()
            .build_hasher()
            .finish();
        bytes = value.to_le_bytes();
    }

    bytes.iter().map(|byte| format!("{byte:02x}")).collect()
}

/// The method and its options for a request. Every dialog is modal to its parent.
pub(crate) fn options<'a>(
    request: &'a DialogRequest,
    token: &'a str,
) -> (&'static str, HashMap<&'static str, Value<'a>>) {
    let mut options: HashMap<&'static str, Value<'a>> = HashMap::new();
    options.insert("handle_token", Value::from(token));
    options.insert("modal", Value::from(true));

    if !request.filters.is_empty() {
        // a(sa(us)): a name, then (0, glob) pairs (1 would be a MIME type).
        let filters: Vec<(String, Vec<(u32, String)>)> = request
            .filters
            .iter()
            .map(|filter| {
                (
                    filter.name.clone(),
                    filter
                        .patterns
                        .iter()
                        .map(|pattern| (0u32, pattern.clone()))
                        .collect(),
                )
            })
            .collect();
        options.insert("filters", Value::from(filters));
    }

    if let Some(folder) = &request.folder {
        // ay, ending in a NUL byte, as the portal wants.
        let mut bytes = folder.as_bytes().to_vec();
        bytes.push(0);
        options.insert("current_folder", Value::from(bytes));
    }

    match request.kind {
        DialogKind::OpenFile => {
            options.insert("multiple", Value::from(request.multiple));
            ("OpenFile", options)
        }
        DialogKind::OpenFolder => {
            options.insert("multiple", Value::from(request.multiple));
            options.insert("directory", Value::from(true));
            ("OpenFile", options)
        }
        DialogKind::SaveFile => {
            if let Some(name) = &request.name {
                options.insert("current_name", Value::from(name.as_str()));
            }
            ("SaveFile", options)
        }
    }
}

/// What the portal's `Response` means: 0 the user chose, 1 the user cancelled, 2 it ended another way.
pub(crate) fn outcome(
    code: u32,
    results: &HashMap<String, OwnedValue>,
) -> Result<DialogOutcome, String> {
    match code {
        0 => {
            let uris: Vec<String> = match results.get("uris") {
                Some(value) => Vec::<String>::try_from(
                    value
                        .try_clone()
                        .map_err(|error| format!("the chosen files could not be read: {error}"))?,
                )
                .map_err(|error| format!("the chosen files could not be read: {error}"))?,
                None => Vec::new(),
            };
            if uris.is_empty() {
                return Err("the portal said a file was chosen but gave none".to_owned());
            }

            uris.iter()
                .map(|uri| uri_to_path(uri))
                .collect::<Result<Vec<_>, _>>()
                .map(DialogOutcome::Chosen)
        }
        1 => Ok(DialogOutcome::Cancelled),
        2 => Err("the portal ended the dialog without an answer".to_owned()),
        other => Err(format!("the portal answered with an unknown code {other}")),
    }
}

/// A local path from a `file://` URI: no host, percent escapes decoded, UTF-8 (a JSON event carries text).
pub(crate) fn uri_to_path(uri: &str) -> Result<String, String> {
    let shown: String = uri.chars().take(256).collect();
    let Some(rest) = uri.strip_prefix("file://") else {
        return Err(format!(
            "the portal gave something that is not a local file: {shown}"
        ));
    };
    if !rest.starts_with('/') {
        return Err(format!("the portal gave a file on another host: {shown}"));
    }

    let bytes = rest.as_bytes();
    let mut decoded = Vec::with_capacity(bytes.len());
    let mut index = 0;
    while index < bytes.len() {
        if bytes[index] == b'%' {
            let hex = bytes
                .get(index + 1..index + 3)
                .and_then(|pair| std::str::from_utf8(pair).ok())
                .and_then(|pair| u8::from_str_radix(pair, 16).ok())
                .ok_or_else(|| format!("the portal gave a malformed file URI: {shown}"))?;
            decoded.push(hex);
            index += 3;
        } else {
            decoded.push(bytes[index]);
            index += 1;
        }
    }

    if decoded.contains(&0) {
        return Err(format!("the portal gave a path with a NUL byte: {shown}"));
    }

    String::from_utf8(decoded)
        .map_err(|_| format!("a chosen path is not UTF-8, which an event cannot carry: {shown}"))
}
