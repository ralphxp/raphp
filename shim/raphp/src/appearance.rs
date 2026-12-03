//! The desktop's light or dark setting (plan P4.7, `docs/protocol/theme.md`), read from the Settings portal and
//! followed while the window backend runs.
//!
//! One thread, started with the window loop: it reads `org.freedesktop.appearance` `color-scheme` once, reports it
//! as `appearance.changed`, then reports each change the portal signals. As in `portal.rs`, only a `unix:` session
//! bus is used and nothing is ever started. Without a portal the event says the setting is not available, once, and
//! the thread ends. Dropping [`AppearanceWatch`] ends the thread.
//!
//! The interface: <https://flatpak.github.io/xdg-desktop-portal/docs/doc-org.freedesktop.portal.Settings.html>.

use std::sync::Arc;

use futures_lite::StreamExt;
use futures_lite::future;
use serde_json::json;
use zbus::zvariant::{OwnedValue, Value};
use zbus::{Connection, MatchRule, MessageStream};

use crate::events::{Event, EventQueue};

const DESTINATION: &str = "org.freedesktop.portal.Desktop";
const OBJECT: &str = "/org/freedesktop/portal/desktop";
pub(crate) const SETTINGS: &str = "org.freedesktop.portal.Settings";
pub(crate) const NAMESPACE: &str = "org.freedesktop.appearance";
pub(crate) const KEY: &str = "color-scheme";

/// The portal's value: 0 no preference, 1 prefers dark, 2 prefers light; anything else is no preference.
pub(crate) fn scheme_name(value: u32) -> &'static str {
    match value {
        1 => "dark",
        2 => "light",
        _ => "no_preference",
    }
}

/// `{"type":"appearance.changed","color_scheme":"dark"}`; with a reason, the setting could not be read.
pub(crate) fn event(scheme: &str, unavailable: Option<&str>) -> Event {
    let mut body = json!({"type": "appearance.changed", "color_scheme": scheme, "available": unavailable.is_none()});
    if let Some(reason) = unavailable {
        body["reason"] = json!(reason.chars().take(512).collect::<String>());
    }

    Event::discrete(body.to_string())
}

/// The watching thread; dropping this ends it.
pub(crate) struct AppearanceWatch {
    _stop: async_channel::Sender<()>,
}

/// Starts watching the desktop's setting on the session bus at `address` (a `unix:` address checked by
/// `portal::session_address`, or the reason there is none).
pub(crate) fn start(address: Result<String, String>, events: Arc<EventQueue>) -> AppearanceWatch {
    let (stop, stopped) = async_channel::bounded::<()>(1);
    let spawned = std::thread::Builder::new()
        .name("raphp-appearance".to_owned())
        .spawn({
            let events = events.clone();
            move || {
                let report = |event: Event| {
                    let _ = events.push_or_report(event, "appearance");
                };
                match address {
                    Ok(address) => zbus::block_on(watch(&address, &report, &stopped)),
                    Err(reason) => report(event("no_preference", Some(&reason))),
                }
            }
        });
    if let Err(error) = spawned {
        let _ = events.push_or_report(
            event(
                "no_preference",
                Some(&format!(
                    "the appearance thread could not be started: {error}"
                )),
            ),
            "appearance",
        );
    }

    AppearanceWatch { _stop: stop }
}

/// Reads the setting, reports it, then reports every change until stopped or the bus goes away.
pub(crate) async fn watch(
    address: &str,
    report: &dyn Fn(Event),
    stop: &async_channel::Receiver<()>,
) {
    let connection = match connect(address).await {
        Ok(connection) => connection,
        Err(reason) => return report(event("no_preference", Some(&reason))),
    };
    // Only the portal's signals are taken (P8.4): any client of the session bus could send one.
    let portal = match portal_name(&connection).await {
        Ok(name) => name,
        Err(reason) => return report(event("no_preference", Some(&reason))),
    };
    // Listen before reading, so that a change between the two cannot be missed.
    let mut changes = match listen(&connection, &portal).await {
        Ok(changes) => changes,
        Err(reason) => return report(event("no_preference", Some(&reason))),
    };
    match read(&connection).await {
        Ok(value) => report(event(scheme_name(value), None)),
        Err(reason) => return report(event("no_preference", Some(&reason))),
    }

    loop {
        let next = future::or(async { changes.next().await }, async {
            let _ = stop.recv().await; // a message, or the sender dropped: both mean stop
            None
        })
        .await;
        let Some(Ok(message)) = next else {
            return;
        };
        let parsed: Result<(String, String, OwnedValue), _> = message.body().deserialize();
        if let Ok((namespace, key, value)) = parsed
            && namespace == NAMESPACE
            && key == KEY
            && let Some(value) = as_u32(&value)
        {
            report(event(scheme_name(value), None));
        }
    }
}

async fn connect(address: &str) -> Result<Connection, String> {
    zbus::connection::Builder::address(address)
        .map_err(|error| format!("the session bus address is not valid: {error}"))?
        .build()
        .await
        .map_err(|error| format!("cannot connect to the session bus: {error}"))
}

/// The portal's unique bus name, the only sender whose signals are taken.
async fn portal_name(connection: &Connection) -> Result<zbus::names::OwnedUniqueName, String> {
    zbus::fdo::DBusProxy::new(connection)
        .await
        .map_err(|error| format!("cannot ask the session bus: {error}"))?
        .get_name_owner(
            zbus::names::BusName::try_from(DESTINATION).map_err(|error| error.to_string())?,
        )
        .await
        .map_err(|error| {
            format!(
                "the settings portal does not answer (no portal, or no appearance setting): {error}"
            )
        })
}

async fn listen(
    connection: &Connection,
    portal: &zbus::names::OwnedUniqueName,
) -> Result<MessageStream, String> {
    let rule = MatchRule::builder()
        .msg_type(zbus::message::Type::Signal)
        .sender(portal.as_str())
        .and_then(|builder| builder.interface(SETTINGS))
        .and_then(|builder| builder.member("SettingChanged"))
        .and_then(|builder| builder.arg(0, NAMESPACE))
        .map_err(|error| format!("cannot listen for the appearance setting: {error}"))?
        .build();

    MessageStream::for_match_rule(rule, connection, Some(8))
        .await
        .map_err(|error| format!("cannot listen for the appearance setting: {error}"))
}

/// `ReadOne`, or the older `Read` (which wraps the value in one more variant) when the portal is older.
async fn read(connection: &Connection) -> Result<u32, String> {
    for method in ["ReadOne", "Read"] {
        let Ok(reply) = connection
            .call_method(
                Some(DESTINATION),
                OBJECT,
                Some(SETTINGS),
                method,
                &(NAMESPACE, KEY),
            )
            .await
        else {
            continue;
        };
        let value: OwnedValue = reply
            .body()
            .deserialize()
            .map_err(|error| format!("the settings portal answered oddly: {error}"))?;

        return as_u32(&value)
            .ok_or_else(|| "the settings portal's color-scheme is not a number".to_owned());
    }

    Err("the settings portal does not answer (no portal, or no appearance setting)".to_owned())
}

/// The number in a value, looking through variants inside variants.
fn as_u32(value: &Value<'_>) -> Option<u32> {
    match value {
        Value::U32(number) => Some(*number),
        Value::Value(inner) => as_u32(inner),
        _ => None,
    }
}
