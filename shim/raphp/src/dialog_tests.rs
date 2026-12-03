//! File dialogs (plan P3.12b, `docs/protocol/dialogs.md`): the commands as they are read, the model and the
//! headless backend through the C functions, and the portal client against a fake portal on a private bus.

use std::collections::HashMap;
use std::ffi::c_char;
use std::ptr;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use serde_json::{Value, json};
use zbus::zvariant::{OwnedObjectPath, OwnedValue, Value as ZValue};

use crate::dialog::{
    DialogFilter, DialogKind, DialogOutcome, DialogRequest, MAX_FILTERS, MAX_OPEN_DIALOGS,
    MAX_PATTERNS, result_event,
};
use crate::events::MAX_EVENT_BYTES;
use crate::portal::{self, PortalJob, session_address, uri_to_path};
use crate::protocol::{Command, ErrorCode, parse_command};
use crate::shim::RaphpShim;
use crate::status::RaphpStatus;
use crate::test_bus::PrivateBus;
use crate::{raphp_headless_advance, raphp_init, raphp_poll, raphp_send, raphp_shutdown};

// ---------------------------------------------------------------- reading the commands

fn read(value: Value) -> Result<Command, (ErrorCode, String)> {
    parse_command(&value).map_err(|error| (error.code, error.message))
}

fn refused(value: Value) -> (ErrorCode, String) {
    match read(value) {
        Ok(command) => panic!("accepted: {command:?}"),
        Err(error) => error,
    }
}

fn request(value: Value) -> DialogRequest {
    match read(value) {
        Ok(Command::DialogOpen { request, .. }) => request,
        other => panic!("not a dialog.open: {other:?}"),
    }
}

#[test]
fn an_open_file_dialog_is_read_with_every_field() {
    let command = read(json!({
        "op": "dialog.open", "id": 3, "window": 1, "kind": "open_file", "title": "Pick",
        "multiple": true, "folder": "/home/me",
        "filters": [{"name": "Text", "patterns": ["*.txt", "*.md"]}],
    }))
    .unwrap();

    assert_eq!(
        command,
        Command::DialogOpen {
            id: 3,
            window: Some(1),
            request: DialogRequest {
                kind: DialogKind::OpenFile,
                title: "Pick".to_owned(),
                multiple: true,
                filters: vec![DialogFilter {
                    name: "Text".to_owned(),
                    patterns: vec!["*.txt".to_owned(), "*.md".to_owned()],
                }],
                folder: Some("/home/me".to_owned()),
                name: None,
            },
        }
    );
}

#[test]
fn the_defaults_are_no_window_no_title_one_choice_and_no_filters() {
    let command =
        read(json!({"op": "dialog.open", "id": 1, "kind": "open_folder", "window": null})).unwrap();

    assert_eq!(
        command,
        Command::DialogOpen {
            id: 1,
            window: None,
            request: DialogRequest {
                kind: DialogKind::OpenFolder,
                title: String::new(),
                multiple: false,
                filters: Vec::new(),
                folder: None,
                name: None,
            },
        }
    );
}

#[test]
fn a_save_dialog_takes_a_suggested_name() {
    let request =
        request(json!({"op": "dialog.open", "id": 1, "kind": "save_file", "name": "report.pdf"}));

    assert_eq!(request.kind, DialogKind::SaveFile);
    assert_eq!(request.name.as_deref(), Some("report.pdf"));
}

#[test]
fn fields_that_do_not_fit_the_kind_are_refused() {
    let cases = [
        (
            json!({"op": "dialog.open", "id": 1, "kind": "save_file", "multiple": true}),
            "\"multiple\" is not for a save_file",
        ),
        (
            json!({"op": "dialog.open", "id": 1, "kind": "open_file", "name": "a"}),
            "\"name\" is only for a save_file",
        ),
        (
            json!({"op": "dialog.open", "id": 1, "kind": "open_folder", "name": "a"}),
            "\"name\" is only for a save_file",
        ),
        (
            json!({"op": "dialog.open", "id": 1, "kind": "open_folder", "filters": []}),
            "\"filters\" are not for an open_folder",
        ),
    ];
    for (command, message) in cases {
        let (code, text) = refused(command);
        assert_eq!(code, ErrorCode::BadField);
        assert!(text.starts_with(message), "{text}");
    }
}

#[test]
fn a_bad_kind_folder_or_name_is_refused() {
    let cases = [
        json!({"op": "dialog.open", "id": 1, "kind": "pick"}),
        json!({"op": "dialog.open", "id": 1, "kind": "open_file", "folder": "relative/dir"}),
        json!({"op": "dialog.open", "id": 1, "kind": "open_file", "folder": "/a\u{0}b"}),
        json!({"op": "dialog.open", "id": 1, "kind": "save_file", "name": "a/b"}),
        json!({"op": "dialog.open", "id": 1, "kind": "save_file", "name": ""}),
        json!({"op": "dialog.open", "id": 1, "kind": "open_file", "multiple": "yes"}),
        json!({"op": "dialog.open", "id": 1, "kind": "open_file", "window": 0}),
    ];
    for command in cases {
        assert_eq!(refused(command.clone()).0, ErrorCode::BadField, "{command}");
    }
}

#[test]
fn the_required_fields_and_unknown_fields_are_checked() {
    assert_eq!(
        refused(json!({"op": "dialog.open", "kind": "open_file"})).0,
        ErrorCode::MissingField
    );
    assert_eq!(
        refused(json!({"op": "dialog.open", "id": 1})).0,
        ErrorCode::MissingField
    );
    assert_eq!(
        refused(json!({"op": "dialog.open", "id": 1, "kind": "open_file", "titel": "x"})).0,
        ErrorCode::UnknownField
    );
    assert_eq!(
        refused(json!({"op": "dialog.close", "id": 1, "why": "x"})).0,
        ErrorCode::UnknownField
    );
}

#[test]
fn a_title_may_be_one_kibibyte_and_no_more() {
    let at_limit = "t".repeat(1024);
    assert_eq!(
        request(json!({"op": "dialog.open", "id": 1, "kind": "open_file", "title": at_limit}))
            .title
            .len(),
        1024
    );
    assert_eq!(
        refused(
            json!({"op": "dialog.open", "id": 1, "kind": "open_file", "title": "t".repeat(1025)})
        )
        .0,
        ErrorCode::BadField
    );
}

fn filters_of(filters: Value) -> Result<Command, (ErrorCode, String)> {
    read(json!({"op": "dialog.open", "id": 1, "kind": "open_file", "filters": filters}))
}

#[test]
fn filters_are_checked_whole() {
    let bad = [
        json!({"name": "x"}),
        json!([{"name": "x"}]),
        json!([{"patterns": ["*"]}]),
        json!([{"name": "", "patterns": ["*"]}]),
        json!([{"name": "x", "patterns": []}]),
        json!([{"name": "x", "patterns": [""]}]),
        json!([{"name": "x", "patterns": [3]}]),
        json!([{"name": "x", "patterns": ["*"], "mime": "text/plain"}]),
        json!(["*.txt"]),
    ];
    for filters in bad {
        let (code, _) = filters_of(filters.clone()).expect_err(&filters.to_string());
        assert_eq!(code, ErrorCode::BadField, "{filters}");
    }
}

#[test]
fn the_filter_limits_hold_at_their_edges() {
    let one = json!({"name": "x", "patterns": ["*"]});
    assert!(filters_of(Value::Array(vec![one.clone(); MAX_FILTERS])).is_ok());
    assert!(filters_of(Value::Array(vec![one; MAX_FILTERS + 1])).is_err());

    let patterns = |count: usize| json!([{"name": "x", "patterns": vec!["*"; count]}]);
    assert!(filters_of(patterns(MAX_PATTERNS)).is_ok());
    assert!(filters_of(patterns(MAX_PATTERNS + 1)).is_err());

    let long =
        |length: usize| json!([{"name": "n".repeat(length), "patterns": ["p".repeat(length)]}]);
    assert!(filters_of(long(256)).is_ok());
    assert!(filters_of(long(257)).is_err());
}

#[test]
fn an_answer_is_read_and_checked() {
    let outcome = |value: Value| match read(value) {
        Ok(Command::DialogSimulate { id, outcome }) => (id, outcome),
        other => panic!("{other:?}"),
    };

    assert_eq!(
        outcome(
            json!({"op": "dialog.simulate", "id": 2, "outcome": "chosen", "paths": ["/a", "/b c"]})
        ),
        (
            2,
            DialogOutcome::Chosen(vec!["/a".to_owned(), "/b c".to_owned()])
        )
    );
    assert_eq!(
        outcome(json!({"op": "dialog.simulate", "id": 2, "outcome": "cancelled"})),
        (2, DialogOutcome::Cancelled)
    );
    assert_eq!(
        outcome(
            json!({"op": "dialog.simulate", "id": 2, "outcome": "failed", "message": "no portal"})
        ),
        (2, DialogOutcome::Failed("no portal".to_owned()))
    );
    assert_eq!(
        outcome(json!({"op": "dialog.simulate", "id": 2, "outcome": "failed"})),
        (2, DialogOutcome::Failed("simulated".to_owned()))
    );

    let bad = [
        json!({"op": "dialog.simulate", "id": 2, "outcome": "chosen"}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "chosen", "paths": []}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "chosen", "paths": ["relative"]}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "chosen", "paths": ["/a"], "message": "x"}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "cancelled", "paths": ["/a"]}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "cancelled", "message": "x"}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "failed", "paths": ["/a"]}),
        json!({"op": "dialog.simulate", "id": 2, "outcome": "done"}),
    ];
    for command in bad {
        assert_eq!(refused(command.clone()).0, ErrorCode::BadField, "{command}");
    }
}

// ---------------------------------------------------------------- the result event

#[test]
fn the_result_event_has_one_shape_for_every_outcome() {
    let parse = |outcome: DialogOutcome| -> Value {
        serde_json::from_str(&result_event(9, &outcome).json).unwrap()
    };

    assert_eq!(
        parse(DialogOutcome::Chosen(vec!["/tmp/a b.txt".to_owned()])),
        json!({"type": "dialog.result", "dialog": 9, "outcome": "chosen", "paths": ["/tmp/a b.txt"]})
    );
    assert_eq!(
        parse(DialogOutcome::Cancelled),
        json!({"type": "dialog.result", "dialog": 9, "outcome": "cancelled", "paths": []})
    );
    assert_eq!(
        parse(DialogOutcome::Failed("no portal".to_owned())),
        json!({"type": "dialog.result", "dialog": 9, "outcome": "failed", "paths": [], "message": "no portal"})
    );
}

#[test]
fn an_answer_too_large_for_one_event_is_reported_as_a_failure() {
    let path = format!("/{}", "p".repeat(4000));
    let count = MAX_EVENT_BYTES / path.len() + 1;
    let event = result_event(1, &DialogOutcome::Chosen(vec![path; count]));
    let value: Value = serde_json::from_str(&event.json).unwrap();

    assert_eq!(value["outcome"], "failed");
    assert!(
        value["message"]
            .as_str()
            .unwrap()
            .contains(&format!("{count} paths"))
    );
    assert!(event.json.len() < 2048);
}

// ---------------------------------------------------------------- the headless backend, through the C functions

fn start() -> *mut RaphpShim {
    let config = "{}";
    let shim = unsafe { raphp_init(config.as_ptr().cast::<c_char>(), config.len()) };
    assert!(!shim.is_null());

    shim
}

fn send(shim: *const RaphpShim, batch: u64, commands: &Value) {
    let text = json!({"batch": batch, "commands": commands}).to_string();
    let status = unsafe { raphp_send(shim, text.as_ptr().cast::<c_char>(), text.len()) };
    assert_eq!(status, RaphpStatus::Ok);
    assert_eq!(unsafe { raphp_headless_advance(shim, 0) }, RaphpStatus::Ok);
}

fn events(shim: *const RaphpShim) -> Vec<Value> {
    let mut buffer = vec![0u8; 256 * 1024];
    let length = unsafe { raphp_poll(shim, buffer.as_mut_ptr().cast::<c_char>(), buffer.len()) };
    if length <= 0 {
        return Vec::new();
    }

    std::str::from_utf8(&buffer[..length as usize])
        .unwrap()
        .lines()
        .map(|line| serde_json::from_str(line).unwrap())
        .collect()
}

fn codes(events: &[Value]) -> Vec<String> {
    events
        .iter()
        .filter(|event| event["type"] == "error")
        .map(|event| event["code"].as_str().unwrap().to_owned())
        .collect()
}

#[test]
fn a_headless_dialog_stays_open_until_answered_and_answers_before_its_batch_is_done() {
    let shim = start();
    send(
        shim,
        1,
        &json!([{"op": "dialog.open", "id": 1, "kind": "open_file", "title": "Pick"}]),
    );
    assert_eq!(
        events(shim),
        vec![json!({"type": "batch.done", "batch": 1, "applied": 1, "failed": 0})]
    );

    send(
        shim,
        2,
        &json!([{"op": "dialog.simulate", "id": 1, "outcome": "chosen", "paths": ["/home/me/a.txt"]}]),
    );
    assert_eq!(
        events(shim),
        vec![
            json!({"type": "dialog.result", "dialog": 1, "outcome": "chosen", "paths": ["/home/me/a.txt"]}),
            json!({"type": "batch.done", "batch": 2, "applied": 1, "failed": 0}),
        ]
    );

    unsafe { raphp_shutdown(shim) };
}

#[test]
fn closing_a_dialog_reports_it_cancelled_once() {
    let shim = start();
    send(
        shim,
        1,
        &json!([{"op": "dialog.open", "id": 4, "kind": "save_file"}]),
    );
    events(shim);

    send(
        shim,
        2,
        &json!([
            {"op": "dialog.close", "id": 4},
            {"op": "dialog.close", "id": 4},
            {"op": "dialog.simulate", "id": 4, "outcome": "cancelled"},
        ]),
    );
    let got = events(shim);

    let results: Vec<&Value> = got
        .iter()
        .filter(|event| event["type"] == "dialog.result")
        .collect();
    assert_eq!(
        results,
        vec![&json!({"type": "dialog.result", "dialog": 4, "outcome": "cancelled", "paths": []})]
    );
    assert_eq!(codes(&got), vec!["unknown_dialog", "unknown_dialog"]);
    assert_eq!(got[1]["target"], 4);

    unsafe { raphp_shutdown(shim) };
}

#[test]
fn dialog_ids_only_go_up_and_a_parent_window_must_exist() {
    let shim = start();
    send(
        shim,
        1,
        &json!([
            {"op": "window.create", "id": 1, "width": 20, "height": 20},
            {"op": "dialog.open", "id": 5, "window": 1, "kind": "open_file"},
            {"op": "dialog.simulate", "id": 5, "outcome": "cancelled"},
            {"op": "dialog.open", "id": 5, "kind": "open_file"},
            {"op": "dialog.open", "id": 3, "kind": "open_file"},
            {"op": "dialog.open", "id": 6, "window": 2, "kind": "open_file"},
            {"op": "dialog.close", "id": 99},
            // A refused id does not use up the series: 6 is still free.
            {"op": "dialog.open", "id": 6, "kind": "open_file"},
        ]),
    );

    let got = events(shim);
    assert_eq!(
        codes(&got),
        vec!["id_reused", "id_reused", "unknown_window", "unknown_dialog"]
    );
    assert_eq!(
        got.last().unwrap(),
        &json!({"type": "batch.done", "batch": 1, "applied": 4, "failed": 4})
    );

    unsafe { raphp_shutdown(shim) };
}

#[test]
fn at_most_sixteen_dialogs_are_open_at_once() {
    let shim = start();
    let opens: Vec<Value> = (1..=MAX_OPEN_DIALOGS as u64 + 1)
        .map(|id| json!({"op": "dialog.open", "id": id, "kind": "open_file"}))
        .collect();
    send(shim, 1, &Value::Array(opens));
    let got = events(shim);
    assert_eq!(codes(&got), vec!["limit"]);
    assert_eq!(got[0]["target"], MAX_OPEN_DIALOGS as u64 + 1);

    // One ends, and another can open (with a new id: the refused one was not used up, but it is lower than none).
    send(
        shim,
        2,
        &json!([
            {"op": "dialog.close", "id": 1},
            {"op": "dialog.open", "id": 17, "kind": "open_file"},
            {"op": "dialog.open", "id": 18, "kind": "open_file"},
        ]),
    );
    assert_eq!(codes(&events(shim)), vec!["limit"]);

    unsafe { raphp_shutdown(shim) };
}

// ---------------------------------------------------------------- the portal client's pieces

#[test]
fn only_a_unix_session_bus_is_used() {
    assert_eq!(
        session_address(Some("unix:path=/run/user/1000/bus"), None),
        Ok("unix:path=/run/user/1000/bus".to_owned())
    );
    assert_eq!(
        session_address(Some("unix:abstract=/tmp/x,guid=1;tcp:host=a"), None),
        Ok("unix:abstract=/tmp/x,guid=1".to_owned())
    );
    assert_eq!(
        session_address(None, Some("/run/user/7")),
        Ok("unix:path=/run/user/7/bus".to_owned())
    );
    assert_eq!(
        session_address(Some(""), Some("/run/user/7")),
        Ok("unix:path=/run/user/7/bus".to_owned())
    );

    for refused in [
        "unixexec:path=/bin/sh",
        "tcp:host=example.org,port=1",
        "autolaunch:",
        "launchd:env=X",
    ] {
        let error = session_address(Some(refused), Some("/run/user/7")).unwrap_err();
        assert!(error.contains("not a unix socket"), "{refused}: {error}");
    }
    assert!(session_address(None, None).is_err());
    assert!(session_address(None, Some("relative")).is_err());
}

#[test]
fn a_file_uri_becomes_a_path() {
    assert_eq!(
        uri_to_path("file:///tmp/a.txt"),
        Ok("/tmp/a.txt".to_owned())
    );
    assert_eq!(
        uri_to_path("file:///home/me/My%20File%25.txt"),
        Ok("/home/me/My File%.txt".to_owned())
    );
    assert_eq!(uri_to_path("file:///caf%C3%A9"), Ok("/café".to_owned()));

    for bad in [
        "https://example.org/a",
        "file://host/a",
        "file:///a%2",
        "file:///a%zz",
        "file:///a%00b",
        "file:///%FF",
    ] {
        assert!(uri_to_path(bad).is_err(), "{bad}");
    }
}

#[test]
fn the_portal_codes_are_told_apart() {
    let uris = |list: Vec<&str>| {
        HashMap::from([(
            "uris".to_owned(),
            OwnedValue::try_from(ZValue::from(list)).unwrap(),
        )])
    };

    assert_eq!(
        portal::outcome(0, &uris(vec!["file:///a", "file:///b%20c"])),
        Ok(DialogOutcome::Chosen(vec![
            "/a".to_owned(),
            "/b c".to_owned()
        ]))
    );
    assert_eq!(
        portal::outcome(1, &HashMap::new()),
        Ok(DialogOutcome::Cancelled)
    );
    assert!(portal::outcome(2, &HashMap::new()).is_err());
    assert!(portal::outcome(3, &HashMap::new()).is_err());
    assert!(
        portal::outcome(0, &HashMap::new()).is_err(),
        "chosen with no files"
    );
    assert!(portal::outcome(0, &uris(vec![])).is_err());
}

#[test]
fn the_options_follow_the_kind() {
    let base = DialogRequest {
        kind: DialogKind::OpenFile,
        title: String::new(),
        multiple: true,
        filters: vec![DialogFilter {
            name: "Text".to_owned(),
            patterns: vec!["*.txt".to_owned()],
        }],
        folder: Some("/home".to_owned()),
        name: None,
    };
    fn keys(options: &HashMap<&'static str, ZValue<'_>>) -> Vec<&'static str> {
        let mut keys: Vec<&'static str> = options.keys().copied().collect();
        keys.sort_unstable();
        keys
    }

    let (method, options) = portal::options(&base, "tok");
    assert_eq!(method, "OpenFile");
    assert_eq!(
        keys(&options),
        vec![
            "current_folder",
            "filters",
            "handle_token",
            "modal",
            "multiple"
        ]
    );
    assert_eq!(options["current_folder"], ZValue::from(b"/home\0".to_vec()));
    assert_eq!(options["handle_token"], ZValue::from("tok"));
    assert_eq!(options["modal"], ZValue::from(true));
    assert_eq!(
        options["filters"],
        ZValue::from(vec![("Text".to_owned(), vec![(0u32, "*.txt".to_owned())])])
    );

    let folder = DialogRequest {
        kind: DialogKind::OpenFolder,
        filters: Vec::new(),
        folder: None,
        ..base.clone()
    };
    let (method, options) = portal::options(&folder, "tok");
    assert_eq!(method, "OpenFile");
    assert_eq!(options["directory"], ZValue::from(true));

    let save = DialogRequest {
        kind: DialogKind::SaveFile,
        multiple: false,
        filters: Vec::new(),
        folder: None,
        name: Some("a.txt".to_owned()),
        ..base
    };
    let (method, options) = portal::options(&save, "tok");
    assert_eq!(method, "SaveFile");
    assert_eq!(
        keys(&options),
        vec!["current_name", "handle_token", "modal"]
    );
}

// ---------------------------------------------------------------- a real round trip, on a private bus

/// What the fake portal was asked.
#[derive(Default)]
struct Log {
    calls: Vec<(String, String, String, Vec<String>)>, // method, parent, title, option names
    closed: Vec<String>,
    /// For each request: its token, its object path and the unique bus name of who asked.
    requests: Vec<(String, String, String)>,
}

struct FakeChooser {
    log: Arc<Mutex<Log>>,
    /// A portal older than 0.9 ignores the token and puts the request elsewhere.
    ignore_token: bool,
}

struct FakeRequest {
    log: Arc<Mutex<Log>>,
    path: String,
}

#[zbus::interface(name = "org.freedesktop.portal.Request")]
impl FakeRequest {
    async fn close(&self) {
        self.log.lock().unwrap().closed.push(self.path.clone());
    }
}

impl FakeChooser {
    /// The title says what to answer: "choose", "cancel", "end" (code 2), "odd" (code 0 with no files), or
    /// "hang" (no answer: the dialog stays open until closed).
    async fn answer(
        &self,
        method: &str,
        header: zbus::message::Header<'_>,
        connection: &zbus::Connection,
        parent: String,
        title: String,
        options: HashMap<String, OwnedValue>,
    ) -> zbus::fdo::Result<OwnedObjectPath> {
        let mut names: Vec<String> = options.keys().cloned().collect();
        names.sort();
        let token: String = options
            .get("handle_token")
            .and_then(|value| String::try_from(value.try_clone().ok()?).ok())
            .unwrap_or_default();
        let sender = header
            .sender()
            .unwrap()
            .as_str()
            .trim_start_matches(':')
            .replace('.', "_");
        let path = if self.ignore_token {
            format!(
                "/org/freedesktop/portal/desktop/request/{sender}/old{}",
                self.log.lock().unwrap().calls.len()
            )
        } else {
            format!("/org/freedesktop/portal/desktop/request/{sender}/{token}")
        };
        self.log
            .lock()
            .unwrap()
            .calls
            .push((method.to_owned(), parent, title.clone(), names));
        let caller = header.sender().unwrap().to_string();
        self.log
            .lock()
            .unwrap()
            .requests
            .push((token.clone(), path.clone(), caller));

        connection
            .object_server()
            .at(
                path.as_str(),
                FakeRequest {
                    log: self.log.clone(),
                    path: path.clone(),
                },
            )
            .await?;

        let results: HashMap<&str, ZValue<'_>> = match title.as_str() {
            "choose" => HashMap::from([(
                "uris",
                ZValue::from(vec!["file:///tmp/one.txt", "file:///tmp/two%20words.txt"]),
            )]),
            _ => HashMap::new(),
        };
        let code: Option<u32> = match title.as_str() {
            "choose" | "odd" => Some(0),
            "cancel" => Some(1),
            "end" => Some(2),
            _ => None,
        };
        if let Some(code) = code
            && self.ignore_token
        {
            // An old portal: the client can only listen at this path once it has the reply, and a real portal
            // answers when the user acts, well after. So the answer is sent a little after the reply.
            let (connection, sender) = (
                connection.clone(),
                header.sender().map(|name| name.as_str().to_owned()),
            );
            let results: HashMap<String, OwnedValue> = results
                .into_iter()
                .map(|(key, value)| (key.to_owned(), OwnedValue::try_from(value).unwrap()))
                .collect();
            let registered_path = path.clone();
            std::thread::spawn(move || {
                std::thread::sleep(Duration::from_millis(200));
                let _ = zbus::block_on(connection.emit_signal(
                    sender.as_deref(),
                    path.as_str(),
                    "org.freedesktop.portal.Request",
                    "Response",
                    &(code, results),
                ));
            });

            return Ok(OwnedObjectPath::try_from(registered_path).unwrap());
        }
        if let Some(code) = code {
            // Sent before the reply: the client listens before it asks, so it must not miss this.
            connection
                .emit_signal(
                    header.sender().map(|name| name.as_str()),
                    path.as_str(),
                    "org.freedesktop.portal.Request",
                    "Response",
                    &(code, results),
                )
                .await?;
        }

        Ok(OwnedObjectPath::try_from(path).unwrap())
    }
}

#[zbus::interface(name = "org.freedesktop.portal.FileChooser")]
impl FakeChooser {
    async fn open_file(
        &self,
        #[zbus(header)] header: zbus::message::Header<'_>,
        #[zbus(connection)] connection: &zbus::Connection,
        parent: String,
        title: String,
        options: HashMap<String, OwnedValue>,
    ) -> zbus::fdo::Result<OwnedObjectPath> {
        self.answer("OpenFile", header, connection, parent, title, options)
            .await
    }

    async fn save_file(
        &self,
        #[zbus(header)] header: zbus::message::Header<'_>,
        #[zbus(connection)] connection: &zbus::Connection,
        parent: String,
        title: String,
        options: HashMap<String, OwnedValue>,
    ) -> zbus::fdo::Result<OwnedObjectPath> {
        self.answer("SaveFile", header, connection, parent, title, options)
            .await
    }
}

fn fake_portal(bus: &PrivateBus, ignore_token: bool) -> (zbus::Connection, Arc<Mutex<Log>>) {
    let log = Arc::new(Mutex::new(Log::default()));
    let chooser = FakeChooser {
        log: log.clone(),
        ignore_token,
    };
    let connection = zbus::block_on(async {
        zbus::connection::Builder::address(bus.address.as_str())
            .unwrap()
            .name("org.freedesktop.portal.Desktop")
            .unwrap()
            .serve_at("/org/freedesktop/portal/desktop", chooser)
            .unwrap()
            .build()
            .await
            .unwrap()
    });

    (connection, log)
}

fn job(
    bus: &PrivateBus,
    id: u64,
    kind: DialogKind,
    title: &str,
) -> (PortalJob, async_channel::Sender<()>) {
    let (sender, receiver) = async_channel::bounded(1);
    let job = PortalJob {
        id,
        address: bus.address.clone(),
        parent: "x11:2a".to_owned(),
        request: DialogRequest {
            kind,
            title: title.to_owned(),
            multiple: false,
            filters: Vec::new(),
            folder: None,
            name: None,
        },
        stop: receiver,
    };

    (job, sender)
}

#[test]
fn the_portal_is_asked_over_the_bus_and_each_answer_is_told_apart() {
    let bus = PrivateBus::start();
    let (_portal, log) = fake_portal(&bus, false);

    let run = |id: u64, kind: DialogKind, title: &str| {
        let (job, _sender) = job(&bus, id, kind, title);
        portal::run(&job)
    };

    assert_eq!(
        run(1, DialogKind::OpenFile, "choose"),
        Some(DialogOutcome::Chosen(vec![
            "/tmp/one.txt".to_owned(),
            "/tmp/two words.txt".to_owned()
        ]))
    );
    assert_eq!(
        run(2, DialogKind::SaveFile, "cancel"),
        Some(DialogOutcome::Cancelled)
    );
    match run(3, DialogKind::OpenFolder, "end") {
        Some(DialogOutcome::Failed(message)) => {
            assert!(message.contains("without an answer"), "{message}")
        }
        other => panic!("{other:?}"),
    }
    assert!(matches!(
        run(4, DialogKind::OpenFile, "odd"),
        Some(DialogOutcome::Failed(_))
    ));

    let log = log.lock().unwrap();
    let methods: Vec<(&str, &str, &str)> = log
        .calls
        .iter()
        .map(|(method, parent, title, _)| (method.as_str(), parent.as_str(), title.as_str()))
        .collect();
    assert_eq!(
        methods,
        vec![
            ("OpenFile", "x11:2a", "choose"),
            ("SaveFile", "x11:2a", "cancel"),
            ("OpenFile", "x11:2a", "end"),
            ("OpenFile", "x11:2a", "odd"),
        ]
    );
    assert_eq!(
        log.calls[2].3,
        vec!["directory", "handle_token", "modal", "multiple"]
    );
    assert!(
        log.closed.is_empty(),
        "nothing was closed: every dialog answered"
    );
}

#[test]
fn an_old_portal_that_ignores_the_token_is_still_heard() {
    let bus = PrivateBus::start();
    let (_portal, _log) = fake_portal(&bus, true);
    let (job, _sender) = job(&bus, 1, DialogKind::OpenFile, "choose");

    assert!(matches!(portal::run(&job), Some(DialogOutcome::Chosen(_))));
}

#[test]
fn stopping_a_dialog_closes_its_request_and_reports_nothing() {
    let bus = PrivateBus::start();
    let (_portal, log) = fake_portal(&bus, false);
    let (job, sender) = job(&bus, 7, DialogKind::OpenFile, "hang");

    let thread = std::thread::spawn(move || portal::run(&job));
    let started = Instant::now();
    while log.lock().unwrap().calls.is_empty() {
        assert!(
            started.elapsed() < Duration::from_secs(10),
            "the portal was never asked"
        );
        std::thread::sleep(Duration::from_millis(5));
    }
    drop(sender); // what `dialog.close` does

    assert_eq!(thread.join().unwrap(), None);
    let log = log.lock().unwrap();
    assert_eq!(log.closed.len(), 1);
    assert!(
        log.closed[0].contains("/raphp_") && log.closed[0].ends_with("_7"),
        "{:?}",
        log.closed
    );
}

#[test]
fn a_stop_that_comes_while_the_dialog_is_being_asked_for_still_closes_it() {
    let bus = PrivateBus::start();
    let (_portal, log) = fake_portal(&bus, false);
    let (job, sender) = job(&bus, 8, DialogKind::OpenFile, "hang");
    drop(sender); // stopped before the thread even started

    assert_eq!(portal::run(&job), None);
    assert_eq!(log.lock().unwrap().closed.len(), 1);
}

#[test]
fn no_portal_on_the_bus_is_a_failure_not_a_cancel() {
    let bus = PrivateBus::start();
    let (job, _sender) = job(&bus, 1, DialogKind::OpenFile, "choose");

    match portal::run(&job) {
        Some(DialogOutcome::Failed(message)) => {
            assert!(
                message.contains("the file chooser portal is not running"),
                "{message}"
            );
        }
        other => panic!("{other:?}"),
    }
}

#[test]
fn a_bus_that_cannot_be_reached_is_a_failure() {
    let (sender, receiver) = async_channel::bounded(1);
    let job = PortalJob {
        id: 1,
        address: "unix:path=/nonexistent/raphp/bus".to_owned(),
        parent: String::new(),
        request: DialogRequest {
            kind: DialogKind::OpenFile,
            title: String::new(),
            multiple: false,
            filters: Vec::new(),
            folder: None,
            name: None,
        },
        stop: receiver,
    };

    assert!(matches!(portal::run(&job), Some(DialogOutcome::Failed(_))));
    drop(sender);
}

#[test]
fn the_shim_can_be_built_without_a_session_bus_in_reach() {
    // Reading the address is pure: a test machine with no session bus loses nothing until a dialog is opened.
    let _ = ptr::null::<u8>();
    assert!(
        session_address(None, None)
            .unwrap_err()
            .contains("no session bus")
    );
}

/// P8.4: the answer is taken only from the portal. Another client on the session bus that sends a `Response` to
/// the very path of the request (here it is told the path; a random token keeps it from guessing) is ignored.
#[test]
fn an_answer_from_a_client_that_is_not_the_portal_is_ignored() {
    let bus = PrivateBus::start();
    let (_portal, log) = fake_portal(&bus, false);
    let (job, stop) = job(&bus, 5, DialogKind::SaveFile, "hang");
    let thread = std::thread::spawn(move || portal::run(&job));

    let started = Instant::now();
    while log.lock().unwrap().requests.is_empty() {
        assert!(started.elapsed() < Duration::from_secs(10));
        std::thread::sleep(Duration::from_millis(5));
    }
    let (_, path, caller) = log.lock().unwrap().requests[0].clone();

    let intruder = zbus::block_on(async {
        zbus::connection::Builder::address(bus.address.as_str())
            .unwrap()
            .build()
            .await
            .unwrap()
    });
    let results: HashMap<&str, ZValue<'_>> =
        HashMap::from([("uris", ZValue::from(vec!["file:///home/victim/.bashrc"]))]);
    zbus::block_on(intruder.emit_signal(
        Some(caller.as_str()),
        path.as_str(),
        "org.freedesktop.portal.Request",
        "Response",
        &(0u32, results),
    ))
    .unwrap();

    std::thread::sleep(Duration::from_millis(200));
    assert!(
        !thread.is_finished(),
        "the dialog ended on an answer that did not come from the portal"
    );
    stop.send_blocking(()).unwrap();
    assert_eq!(thread.join().unwrap(), None, "stopped, not answered");
}

/// P8.4: the request's token is not guessable from the process and the dialog's number.
#[test]
fn two_requests_with_the_same_number_get_different_tokens() {
    let bus = PrivateBus::start();
    let (_portal, log) = fake_portal(&bus, false);
    for _ in 0..2 {
        let (job, _stop) = job(&bus, 7, DialogKind::OpenFile, "cancel");
        assert_eq!(portal::run(&job), Some(DialogOutcome::Cancelled));
    }
    let tokens: Vec<String> = log
        .lock()
        .unwrap()
        .requests
        .iter()
        .map(|(token, _, _)| token.clone())
        .collect();
    assert_eq!(tokens.len(), 2);
    assert_ne!(tokens[0], tokens[1]);
    assert!(!tokens[0].contains(&std::process::id().to_string()));
}
