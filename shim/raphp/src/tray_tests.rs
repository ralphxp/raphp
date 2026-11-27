//! The tray icon (plan P3.12c, `docs/protocol/tray.md`): the commands as they are read, the model and the headless
//! backend through the C functions, and the StatusNotifierItem against a fake tray host on a private bus.

use std::collections::HashMap;
use std::ffi::c_char;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use futures_lite::StreamExt;
use serde_json::{Value, json};
use zbus::zvariant::{OwnedObjectPath, OwnedValue};
use zbus::{MatchRule, MessageStream};

use crate::events::Event;
use crate::protocol::{Command, ErrorCode, parse_command};
use crate::shim::RaphpShim;
use crate::sni::{self, TrayJob, WATCHER, bus_name};
use crate::status::RaphpStatus;
use crate::test_bus::PrivateBus;
use crate::tray::{
    MAX_ITEM_ID, MAX_MENU_ENTRIES, MAX_TRAYS, MenuEntry, TrayChange, TraySimulated, TraySpec,
    TrayStatus, activated_event, menu_event, status_event,
};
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

fn shown(value: Value) -> TraySpec {
    match read(value) {
        Ok(Command::TrayShow { spec, .. }) => spec,
        other => panic!("not a tray.show: {other:?}"),
    }
}

fn item(item: u64, label: &str, enabled: bool, checked: Option<bool>) -> MenuEntry {
    MenuEntry::Item {
        item,
        label: label.to_owned(),
        enabled,
        checked,
    }
}

#[test]
fn a_tray_icon_is_read_with_every_field() {
    let spec = shown(json!({
        "op": "tray.show", "id": 1, "icon": "mail-unread", "title": "Mail", "tooltip": "3 unread",
        "menu": [
            {"item": 1, "label": "Open"},
            {"item": 2, "label": "Do_not disturb", "checked": true},
            {"separator": true},
            {"item": 3, "label": "Quit", "enabled": false, "checked": null},
        ],
    }));

    assert_eq!(
        spec,
        TraySpec {
            icon: "mail-unread".to_owned(),
            title: "Mail".to_owned(),
            tooltip: "3 unread".to_owned(),
            menu: vec![
                item(1, "Open", true, None),
                item(2, "Do_not disturb", true, Some(true)),
                MenuEntry::Separator,
                item(3, "Quit", false, None),
            ],
        }
    );
}

#[test]
fn only_the_icon_is_needed_and_it_is_a_theme_name_or_an_absolute_path() {
    assert_eq!(
        shown(json!({"op": "tray.show", "id": 1, "icon": "/opt/app/icon.png"})),
        TraySpec {
            icon: "/opt/app/icon.png".to_owned(),
            ..TraySpec::default()
        }
    );
    assert_eq!(
        shown(json!({"op": "tray.show", "id": 1, "icon": "org.example.App_2-symbolic"})).icon,
        "org.example.App_2-symbolic"
    );

    assert_eq!(
        refused(json!({"op": "tray.show", "id": 1})).0,
        ErrorCode::MissingField
    );
    for icon in [
        "",
        "icons/app.png",
        "../app",
        "app icon",
        "app\u{e9}",
        "/a\u{0}b",
    ] {
        let (code, message) = refused(json!({"op": "tray.show", "id": 1, "icon": icon}));
        assert_eq!(code, ErrorCode::BadField, "{icon:?}");
        assert!(message.contains("icon name"), "{message}");
    }
    assert_eq!(
        refused(json!({"op": "tray.show", "id": 1, "icon": 7})).0,
        ErrorCode::BadField
    );
    let long = format!("/{}", "a".repeat(4095));
    assert_eq!(
        shown(json!({"op": "tray.show", "id": 1, "icon": long}))
            .icon
            .len(),
        4096
    );
    let longer = format!("/{}", "a".repeat(4096));
    assert_eq!(
        refused(json!({"op": "tray.show", "id": 1, "icon": longer})).0,
        ErrorCode::BadField
    );
}

#[test]
fn the_title_and_tooltip_may_be_one_kibibyte_and_no_more() {
    for field in ["title", "tooltip"] {
        let mut command = json!({"op": "tray.show", "id": 1, "icon": "a"});
        command[field] = json!("x".repeat(1024));
        assert!(read(command.clone()).is_ok());
        command[field] = json!("x".repeat(1025));
        assert_eq!(refused(command).0, ErrorCode::BadField);
    }
}

fn menu_of(menu: Value) -> Result<Command, (ErrorCode, String)> {
    read(json!({"op": "tray.show", "id": 1, "icon": "a", "menu": menu}))
}

#[test]
fn a_menu_is_checked_whole() {
    let wrong = [
        (json!({"item": 1}), "label"),
        (json!("Open"), "must be an object"),
        (json!({"label": "Open"}), "\"item\" id"),
        (json!({"item": 0, "label": "Open"}), "\"item\" id"),
        (json!({"item": -1, "label": "Open"}), "\"item\" id"),
        (json!({"item": 1.5, "label": "Open"}), "\"item\" id"),
        (json!({"item": 1, "label": 3}), "label"),
        (json!({"item": 1, "label": "x".repeat(1025)}), "label"),
        (json!({"item": 1, "label": "a", "enabled": 1}), "enabled"),
        (
            json!({"item": 1, "label": "a", "checked": "yes"}),
            "checked",
        ),
        (json!({"item": 1, "label": "a", "icon": "x"}), "\"icon\""),
        (json!({"separator": false}), "separator"),
        (json!({"separator": true, "label": "x"}), "separator"),
    ];
    for (entry, words) in wrong {
        let (code, message) = menu_of(json!([{"item": 9, "label": "fine"}, entry])).unwrap_err();
        assert_eq!(code, ErrorCode::BadField, "{entry}");
        assert!(
            message.starts_with("menu[1]") && message.contains(words),
            "{entry}: {message}"
        );
    }

    let (code, message) =
        menu_of(json!([{"item": 4, "label": "a"}, {"item": 4, "label": "b"}])).unwrap_err();
    assert_eq!(code, ErrorCode::BadField);
    assert!(message.contains("used twice"), "{message}");

    assert_eq!(
        menu_of(json!({"item": 1})).unwrap_err().0,
        ErrorCode::BadField
    );
    assert_eq!(menu_of(json!(null)).unwrap_err().0, ErrorCode::BadField);
    assert!(menu_of(json!([])).is_ok());
    assert!(menu_of(json!([{"item": 1, "label": ""}])).is_ok());
}

#[test]
fn the_menu_limits_hold_at_their_edges() {
    assert!(menu_of(json!([{"item": MAX_ITEM_ID, "label": "a"}])).is_ok());
    assert!(menu_of(json!([{"item": MAX_ITEM_ID + 1, "label": "a"}])).is_err());
    assert!(menu_of(json!([{"item": 1, "label": "x".repeat(1024)}])).is_ok());

    let full: Vec<Value> = (1..=MAX_MENU_ENTRIES as u64)
        .map(|id| json!({"item": id, "label": "a"}))
        .collect();
    assert!(menu_of(json!(full)).is_ok());
    let mut over = full;
    over.push(json!({"separator": true}));
    let (code, message) = menu_of(json!(over)).unwrap_err();
    assert_eq!(code, ErrorCode::BadField);
    assert!(message.contains("at most 64"), "{message}");
}

#[test]
fn tray_set_changes_only_the_fields_it_names() {
    let Ok(Command::TraySet { id, change }) =
        read(json!({"op": "tray.set", "id": 3, "tooltip": "new", "menu": []}))
    else {
        panic!("not a tray.set");
    };
    assert_eq!(id, 3);
    assert_eq!(
        change,
        TrayChange {
            tooltip: Some("new".to_owned()),
            menu: Some(Vec::new()),
            ..TrayChange::default()
        }
    );

    let mut spec = TraySpec {
        icon: "a".to_owned(),
        title: "T".to_owned(),
        tooltip: "old".to_owned(),
        menu: vec![MenuEntry::Separator],
    };
    change.apply(&mut spec);
    assert_eq!(
        spec,
        TraySpec {
            icon: "a".to_owned(),
            title: "T".to_owned(),
            tooltip: "new".to_owned(),
            menu: Vec::new(),
        }
    );

    TrayChange {
        icon: Some("b".to_owned()),
        title: Some("U".to_owned()),
        ..TrayChange::default()
    }
    .apply(&mut spec);
    assert_eq!((spec.icon.as_str(), spec.title.as_str()), ("b", "U"));

    assert!(matches!(
        read(json!({"op": "tray.set", "id": 3})),
        Ok(Command::TraySet { change, .. }) if change == TrayChange::default()
    ));
    assert_eq!(
        refused(json!({"op": "tray.set", "id": 3, "icon": "no good"})).0,
        ErrorCode::BadField
    );
    assert_eq!(
        refused(json!({"op": "tray.set", "id": 3, "colour": "red"})).0,
        ErrorCode::UnknownField
    );
    assert_eq!(
        refused(json!({"op": "tray.hide", "id": 3, "now": true})).0,
        ErrorCode::UnknownField
    );
    assert_eq!(
        refused(json!({"op": "tray.hide"})).0,
        ErrorCode::MissingField
    );
}

fn simulated(value: Value) -> Result<TraySimulated, (ErrorCode, String)> {
    let mut command = json!({"op": "tray.simulate", "id": 1});
    for (key, field) in value.as_object().unwrap() {
        command[key] = field.clone();
    }
    read(command).map(|command| match command {
        Command::TraySimulate { event, .. } => event,
        other => panic!("not a tray.simulate: {other:?}"),
    })
}

#[test]
fn a_simulated_event_is_read_and_checked() {
    assert_eq!(
        simulated(json!({"event": "activated"})),
        Ok(TraySimulated::Activated)
    );
    assert_eq!(
        simulated(json!({"event": "menu", "item": 4})),
        Ok(TraySimulated::Menu(4))
    );
    assert_eq!(
        simulated(json!({"event": "status", "status": "shown"})),
        Ok(TraySimulated::Status(TrayStatus::Shown))
    );
    assert_eq!(
        simulated(json!({"event": "status", "status": "unavailable"})),
        Ok(TraySimulated::Status(TrayStatus::Unavailable(
            "simulated".to_owned()
        )))
    );
    assert_eq!(
        simulated(json!({"event": "status", "status": "unavailable", "message": "gone"})),
        Ok(TraySimulated::Status(TrayStatus::Unavailable(
            "gone".to_owned()
        )))
    );

    for wrong in [
        json!({"event": "clicked"}),
        json!({"event": "menu"}),
        json!({"event": "activated", "item": 1}),
        json!({"event": "activated", "status": "shown"}),
        json!({"event": "activated", "message": "x"}),
        json!({"event": "menu", "item": 1, "status": "shown"}),
        json!({"event": "menu", "item": 1, "message": "x"}),
        json!({"event": "status"}),
        json!({"event": "status", "status": "hidden"}),
        json!({"event": "status", "status": "shown", "message": "x"}),
        json!({"event": "status", "status": "shown", "item": 1}),
        json!({"event": "menu", "item": "1"}),
    ] {
        assert_eq!(
            simulated(wrong.clone()).unwrap_err().0,
            ErrorCode::BadField,
            "{wrong}"
        );
    }
    assert_eq!(simulated(json!({})).unwrap_err().0, ErrorCode::MissingField);
}

#[test]
fn the_events_have_one_shape_each() {
    let read = |event: Event| serde_json::from_str::<Value>(&event.json).unwrap();

    assert_eq!(
        read(status_event(2, &TrayStatus::Shown)),
        json!({"type": "tray.status", "tray": 2, "status": "shown"})
    );
    assert_eq!(
        read(status_event(
            2,
            &TrayStatus::Unavailable("no host".to_owned())
        )),
        json!({"type": "tray.status", "tray": 2, "status": "unavailable", "message": "no host"})
    );
    assert_eq!(
        read(activated_event(2)),
        json!({"type": "tray.activated", "tray": 2})
    );
    assert_eq!(
        read(menu_event(2, 7)),
        json!({"type": "tray.menu", "tray": 2, "item": 7})
    );
    let long = read(status_event(1, &TrayStatus::Unavailable("é".repeat(2000))));
    assert_eq!(long["message"].as_str().unwrap().chars().count(), 1024);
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

/// The events of a batch without its `batch.done`, which is checked to be last.
fn answer(shim: *const RaphpShim, batch: u64, commands: &Value) -> Vec<Value> {
    send(shim, batch, commands);
    let mut events = events(shim);
    let done = events.pop().expect("no batch.done");
    assert_eq!(done["type"], "batch.done", "{done}");
    assert_eq!(done["batch"], batch);

    events
}

fn codes(events: &[Value]) -> Vec<String> {
    events
        .iter()
        .map(|event| {
            if event["type"] == "error" {
                event["code"].as_str().unwrap().to_owned()
            } else {
                event["type"].as_str().unwrap().to_owned()
            }
        })
        .collect()
}

#[test]
fn a_headless_tray_icon_says_it_is_unavailable_and_can_still_be_driven() {
    let shim = start();

    let shown = answer(
        shim,
        1,
        &json!([{"op": "tray.show", "id": 1, "icon": "a", "menu": [
            {"item": 5, "label": "Open"}, {"item": 6, "label": "Off", "enabled": false},
        ]}]),
    );
    assert_eq!(
        shown,
        vec![
            json!({"type": "tray.status", "tray": 1, "status": "unavailable",
            "message": "this backend shows no tray icons"})
        ]
    );

    let driven = answer(
        shim,
        2,
        &json!([
            {"op": "tray.simulate", "id": 1, "event": "activated"},
            {"op": "tray.simulate", "id": 1, "event": "menu", "item": 5},
            {"op": "tray.simulate", "id": 1, "event": "status", "status": "shown"},
        ]),
    );
    assert_eq!(
        driven,
        vec![
            json!({"type": "tray.activated", "tray": 1}),
            json!({"type": "tray.menu", "tray": 1, "item": 5}),
            json!({"type": "tray.status", "tray": 1, "status": "shown"}),
        ]
    );

    // A disabled item or one not in the menu cannot be chosen; after tray.set it can.
    let refused = answer(
        shim,
        3,
        &json!([
            {"op": "tray.simulate", "id": 1, "event": "menu", "item": 6},
            {"op": "tray.simulate", "id": 1, "event": "menu", "item": 7},
            {"op": "tray.set", "id": 1, "menu": [{"item": 7, "label": "New"}]},
            {"op": "tray.simulate", "id": 1, "event": "menu", "item": 7},
            {"op": "tray.simulate", "id": 1, "event": "menu", "item": 5},
        ]),
    );
    assert_eq!(
        codes(&refused),
        ["bad_field", "bad_field", "tray.menu", "bad_field"]
    );
    assert!(
        refused[0]["message"]
            .as_str()
            .unwrap()
            .contains("no enabled item 6")
    );

    unsafe { raphp_shutdown(shim) };
}

#[test]
fn tray_ids_only_go_up_a_hidden_icon_is_unknown_and_four_is_the_limit() {
    let shim = start();
    let show = |id: u64| json!({"op": "tray.show", "id": id, "icon": "a"});

    let first = answer(
        shim,
        1,
        &json!([show(2), show(2), show(1), {"op": "tray.hide", "id": 2}, show(2)]),
    );
    assert_eq!(
        codes(&first),
        ["tray.status", "id_reused", "id_reused", "id_reused"]
    );

    let unknown = answer(
        shim,
        2,
        &json!([
            {"op": "tray.hide", "id": 2},
            {"op": "tray.set", "id": 2, "title": "x"},
            {"op": "tray.simulate", "id": 2, "event": "activated"},
            {"op": "tray.hide", "id": 9},
        ]),
    );
    assert_eq!(
        codes(&unknown),
        [
            "unknown_tray",
            "unknown_tray",
            "unknown_tray",
            "unknown_tray"
        ]
    );
    assert_eq!(unknown[0]["target"], 2);

    let many: Vec<Value> = (3..=3 + MAX_TRAYS as u64).map(show).collect();
    let limited = answer(shim, 3, &json!(many));
    assert_eq!(
        codes(&limited),
        [
            "tray.status",
            "tray.status",
            "tray.status",
            "tray.status",
            "limit"
        ]
    );
    // The refused id was not used: a hide makes room for it.
    let room = answer(shim, 4, &json!([{"op": "tray.hide", "id": 3}, show(7)]));
    assert_eq!(codes(&room), ["tray.status"]);

    unsafe { raphp_shutdown(shim) };
}

// ---------------------------------------------------------------- a real StatusNotifierItem, on a private bus

/// A tray host: owns the watcher's name and records who registered.
struct FakeWatcher {
    registered: Arc<Mutex<Vec<String>>>,
    refuse: bool,
}

#[zbus::interface(name = "org.kde.StatusNotifierWatcher")]
impl FakeWatcher {
    async fn register_status_notifier_item(&self, service: String) -> zbus::fdo::Result<()> {
        if self.refuse {
            return Err(zbus::fdo::Error::AccessDenied("not today".to_owned()));
        }
        self.registered.lock().unwrap().push(service);
        Ok(())
    }
}

fn watcher(bus: &PrivateBus, refuse: bool) -> (zbus::Connection, Arc<Mutex<Vec<String>>>) {
    let registered = Arc::new(Mutex::new(Vec::new()));
    let connection = zbus::block_on(async {
        zbus::connection::Builder::address(bus.address.as_str())
            .unwrap()
            .name(WATCHER)
            .unwrap()
            .serve_at(
                "/StatusNotifierWatcher",
                FakeWatcher {
                    registered: registered.clone(),
                    refuse,
                },
            )
            .unwrap()
            .build()
            .await
            .unwrap()
    });

    (connection, registered)
}

fn client(bus: &PrivateBus) -> zbus::Connection {
    zbus::block_on(async {
        zbus::connection::Builder::address(bus.address.as_str())
            .unwrap()
            .build()
            .await
            .unwrap()
    })
}

/// An icon running on its own thread, as the window backend runs one, with what it reports.
struct Running {
    id: u64,
    wanted: Arc<Mutex<TraySpec>>,
    wake: Option<async_channel::Sender<()>>,
    reported: Arc<Mutex<Vec<Value>>>,
    thread: Option<std::thread::JoinHandle<()>>,
}

impl Running {
    fn start(address: Result<String, String>, id: u64, spec: TraySpec) -> Self {
        let wanted = Arc::new(Mutex::new(spec));
        let (wake, woken) = async_channel::bounded(1);
        let reported = Arc::new(Mutex::new(Vec::new()));
        let sink = reported.clone();
        let job = TrayJob {
            id,
            address,
            wanted: wanted.clone(),
            wake: woken,
            report: Arc::new(move |event: Event| {
                sink.lock()
                    .unwrap()
                    .push(serde_json::from_str(&event.json).unwrap());
            }),
        };
        let thread = std::thread::spawn(move || sni::run(&job));

        Self {
            id,
            wanted,
            wake: Some(wake),
            reported,
            thread: Some(thread),
        }
    }

    fn set(&self, spec: TraySpec) {
        *self.wanted.lock().unwrap() = spec;
        let _ = self.wake.as_ref().unwrap().try_send(());
    }

    /// Waits until `count` events have been reported, and returns them all.
    fn wait_for(&self, count: usize) -> Vec<Value> {
        let deadline = Instant::now() + Duration::from_secs(10);
        loop {
            let reported = self.reported.lock().unwrap().clone();
            if reported.len() >= count || Instant::now() > deadline {
                return reported;
            }
            std::thread::sleep(Duration::from_millis(10));
        }
    }

    fn stop(&mut self) {
        self.wake = None;
        self.thread.take().unwrap().join().unwrap();
    }
}

impl Drop for Running {
    fn drop(&mut self) {
        self.wake = None;
        if let Some(thread) = self.thread.take() {
            let _ = thread.join();
        }
    }
}

fn status(id: u64, shown: bool, message: &str) -> Value {
    if shown {
        json!({"type": "tray.status", "tray": id, "status": "shown"})
    } else {
        json!({"type": "tray.status", "tray": id, "status": "unavailable", "message": message})
    }
}

const NO_HOST: &str = "no tray host is running (on GNOME, the AppIndicator extension is off)";

fn wait_until(what: &str, mut done: impl FnMut() -> bool) {
    let deadline = Instant::now() + Duration::from_secs(10);
    while !done() {
        assert!(Instant::now() < deadline, "timed out waiting for {what}");
        std::thread::sleep(Duration::from_millis(10));
    }
}

fn has_owner(client: &zbus::Connection, name: &str) -> bool {
    zbus::block_on(async {
        zbus::fdo::DBusProxy::new(client)
            .await
            .unwrap()
            .name_has_owner(name.try_into().unwrap())
            .await
            .unwrap()
    })
}

fn spec() -> TraySpec {
    TraySpec {
        icon: "mail-unread".to_owned(),
        title: "Mail".to_owned(),
        tooltip: "3 unread".to_owned(),
        menu: vec![
            item(4, "Open_inbox", true, None),
            MenuEntry::Separator,
            item(5, "Mute", true, Some(true)),
            item(6, "Off", false, Some(false)),
        ],
    }
}

#[test]
fn the_icon_follows_the_tray_host_as_it_comes_and_goes() {
    let bus = PrivateBus::start();
    let client = client(&bus);

    // No host: unavailable, and the icon waits on the bus for one.
    let mut icon = Running::start(Ok(bus.address.clone()), 1, spec());
    assert_eq!(icon.wait_for(1), [status(1, false, NO_HOST)]);
    wait_until("the icon's name", || has_owner(&client, &bus_name(1)));

    // A host starts: the icon registers with it by its name and is shown.
    let (_first_host, registered) = watcher(&bus, false);
    assert_eq!(icon.wait_for(2)[1], status(1, true, ""));
    assert_eq!(*registered.lock().unwrap(), [bus_name(1)]);

    // Another host takes the name over: the icon registers with it, and PHP, for whom nothing changed, is not told.
    let (host, replaced) = watcher(&bus, false);
    wait_until("the new host's registration", || {
        replaced.lock().unwrap().len() == 1
    });
    std::thread::sleep(Duration::from_millis(100));
    assert_eq!(
        icon.reported.lock().unwrap().len(),
        2,
        "a status that did not change is not repeated"
    );

    // It goes away, and comes back: told each time, registered again.
    drop(host);
    assert_eq!(
        icon.wait_for(3)[2],
        status(1, false, "the tray host went away")
    );
    let (_host, again) = watcher(&bus, false);
    assert_eq!(icon.wait_for(4)[3], status(1, true, ""));
    assert_eq!(*again.lock().unwrap(), [bus_name(1)]);

    // Hiding ends the thread and frees the name, which is how a host learns that the icon is gone.
    icon.stop();
    wait_until("the name to go", || !has_owner(&client, &bus_name(1)));
    assert_eq!(
        icon.reported.lock().unwrap().len(),
        4,
        "nothing after the end"
    );
}

#[test]
fn a_host_that_refuses_the_icon_or_no_bus_is_unavailable_never_an_error() {
    let bus = PrivateBus::start();
    let (_host, _) = watcher(&bus, true);
    let icon = Running::start(Ok(bus.address.clone()), 2, spec());
    let reported = icon.wait_for(1);
    assert_eq!(reported[0]["status"], "unavailable");
    let message = reported[0]["message"].as_str().unwrap();
    assert!(
        message.starts_with("the tray host refused the icon") && message.contains("not today"),
        "{message}"
    );

    let unreachable = Running::start(
        Ok("unix:path=/nonexistent/raphp-no-bus".to_owned()),
        3,
        spec(),
    );
    let reported = unreachable.wait_for(1);
    assert_eq!(reported[0]["status"], "unavailable");
    assert!(
        reported[0]["message"]
            .as_str()
            .unwrap()
            .starts_with("cannot connect to the session bus"),
        "{}",
        reported[0]
    );

    let no_address = Running::start(Err("no session bus".to_owned()), 4, spec());
    assert_eq!(no_address.wait_for(1), [status(4, false, "no session bus")]);
}

fn property(client: &zbus::Connection, id: u64, interface: &str, name: &str) -> OwnedValue {
    let path = if interface == "com.canonical.dbusmenu" {
        "/MenuBar"
    } else {
        "/StatusNotifierItem"
    };
    zbus::block_on(async {
        let reply = client
            .call_method(
                Some(bus_name(id).as_str()),
                path,
                Some("org.freedesktop.DBus.Properties"),
                "Get",
                &(interface, name),
            )
            .await
            .unwrap();
        reply.body().deserialize::<OwnedValue>().unwrap()
    })
}

fn item_property<T>(client: &zbus::Connection, id: u64, name: &str) -> T
where
    T: TryFrom<OwnedValue>,
    T::Error: std::fmt::Debug,
{
    T::try_from(property(client, id, "org.kde.StatusNotifierItem", name)).unwrap()
}

type Node = (i32, HashMap<String, OwnedValue>, Vec<OwnedValue>);
/// (icon name, icon pixmaps, title, text).
type ToolTip = (String, Vec<(i32, i32, Vec<u8>)>, String, String);

fn layout(client: &zbus::Connection, id: u64, parent: i32, depth: i32) -> (u32, Node) {
    zbus::block_on(async {
        let reply = client
            .call_method(
                Some(bus_name(id).as_str()),
                "/MenuBar",
                Some("com.canonical.dbusmenu"),
                "GetLayout",
                &(parent, depth, Vec::<String>::new()),
            )
            .await
            .unwrap();
        reply.body().deserialize::<(u32, Node)>().unwrap()
    })
}

/// The children of a node as (id, properties as plain JSON-ish text).
fn children(node: &Node) -> Vec<(i32, Vec<(String, String)>)> {
    node.2
        .iter()
        .map(|child| {
            let (id, properties, _): Node = child.try_clone().unwrap().try_into().unwrap();
            let mut properties: Vec<(String, String)> = properties
                .into_iter()
                .map(|(key, value)| (key, format!("{value:?}")))
                .collect();
            properties.sort();
            (id, properties)
        })
        .collect()
}

fn menu_call(
    client: &zbus::Connection,
    id: u64,
    method: &str,
    body: &(impl zbus::export::serde::Serialize + zbus::zvariant::DynamicType),
) {
    zbus::block_on(async {
        client
            .call_method(
                Some(bus_name(id).as_str()),
                "/MenuBar",
                Some("com.canonical.dbusmenu"),
                method,
                body,
            )
            .await
            .unwrap();
    });
}

fn click(client: &zbus::Connection, id: u64, item: i32) {
    menu_call(
        client,
        id,
        "Event",
        &(item, "clicked", zbus::zvariant::Value::from(0i32), 0u32),
    );
}

#[test]
fn a_host_reads_the_icon_and_its_menu_and_is_heard() {
    let bus = PrivateBus::start();
    let (_host, _) = watcher(&bus, false);
    let client = client(&bus);
    let icon = Running::start(Ok(bus.address.clone()), 7, spec());
    assert_eq!(icon.wait_for(1), [status(7, true, "")]);

    assert_eq!(
        item_property::<String>(&client, 7, "IconName"),
        "mail-unread"
    );
    assert_eq!(item_property::<String>(&client, 7, "Title"), "Mail");
    assert_eq!(item_property::<String>(&client, 7, "Status"), "Active");
    assert_eq!(
        item_property::<String>(&client, 7, "Category"),
        "ApplicationStatus"
    );
    assert!(!item_property::<bool>(&client, 7, "ItemIsMenu"));
    assert_eq!(
        item_property::<OwnedObjectPath>(&client, 7, "Menu").as_str(),
        "/MenuBar"
    );
    let (_, _, title, text): ToolTip = item_property(&client, 7, "ToolTip");
    assert_eq!((title.as_str(), text.as_str()), ("Mail", "3 unread"));
    assert_eq!(
        u32::try_from(property(&client, 7, "com.canonical.dbusmenu", "Version")).unwrap(),
        3
    );

    let (revision, root) = layout(&client, 7, 0, -1);
    assert_eq!(revision, 1);
    assert_eq!(root.0, 0);
    let separator = i32::try_from(MAX_ITEM_ID + 2).unwrap();
    let text = |value: &str| {
        format!(
            "{:?}",
            OwnedValue::try_from(zbus::zvariant::Value::from(value)).unwrap()
        )
    };
    let flag = |value: bool| format!("{:?}", OwnedValue::from(value));
    let number = |value: i32| format!("{:?}", OwnedValue::from(value));
    assert_eq!(
        children(&root),
        vec![
            (
                4,
                vec![
                    ("enabled".to_owned(), flag(true)),
                    ("label".to_owned(), text("Open__inbox")),
                ]
            ),
            (separator, vec![("type".to_owned(), text("separator"))]),
            (
                5,
                vec![
                    ("enabled".to_owned(), flag(true)),
                    ("label".to_owned(), text("Mute")),
                    ("toggle-state".to_owned(), number(1)),
                    ("toggle-type".to_owned(), text("checkmark")),
                ]
            ),
            (
                6,
                vec![
                    ("enabled".to_owned(), flag(false)),
                    ("label".to_owned(), text("Off")),
                    ("toggle-state".to_owned(), number(0)),
                    ("toggle-type".to_owned(), text("checkmark")),
                ]
            ),
        ]
    );
    assert!(
        layout(&client, 7, 0, 0).1.2.is_empty(),
        "depth 0: no children"
    );
    assert_eq!(layout(&client, 7, 5, -1).1.0, 5);

    // Clicks: an enabled item is heard; a disabled one, a separator, the root and other events are not.
    click(&client, 7, 6);
    click(&client, 7, separator);
    click(&client, 7, 0);
    menu_call(
        &client,
        7,
        "Event",
        &(5, "hovered", zbus::zvariant::Value::from(0i32), 0u32),
    );
    click(&client, 7, 5);
    menu_call(
        &client,
        7,
        "EventGroup",
        &(vec![
            (4, "clicked", zbus::zvariant::Value::from(0i32), 0u32),
            (99, "clicked", zbus::zvariant::Value::from(0i32), 0u32),
        ],),
    );
    zbus::block_on(async {
        client
            .call_method(
                Some(bus_name(7).as_str()),
                "/StatusNotifierItem",
                Some("org.kde.StatusNotifierItem"),
                "Activate",
                &(10i32, 20i32),
            )
            .await
            .unwrap();
    });
    assert_eq!(
        icon.wait_for(4)[1..],
        [
            json!({"type": "tray.menu", "tray": 7, "item": 5}),
            json!({"type": "tray.menu", "tray": 7, "item": 4}),
            json!({"type": "tray.activated", "tray": 7}),
        ]
    );
}

#[test]
fn a_change_is_shown_and_the_host_is_told_only_what_changed() {
    let bus = PrivateBus::start();
    let (_host, _) = watcher(&bus, false);
    let client = client(&bus);
    let icon = Running::start(Ok(bus.address.clone()), 8, spec());
    assert_eq!(icon.wait_for(1), [status(8, true, "")]);

    // Record every signal the icon sends.
    let signals = Arc::new(Mutex::new(Vec::<String>::new()));
    let mut stream = zbus::block_on(async {
        let rule = MatchRule::builder()
            .msg_type(zbus::message::Type::Signal)
            .sender(bus_name(8))
            .unwrap()
            .build();
        MessageStream::for_match_rule(rule, &client, Some(64))
            .await
            .unwrap()
    });
    let sink = signals.clone();
    std::thread::spawn(move || {
        zbus::block_on(async {
            while let Some(Ok(message)) = stream.next().await {
                let header = message.header();
                let member = header.member().map(|m| m.to_string()).unwrap_or_default();
                let detail = if member == "LayoutUpdated" {
                    let (revision, parent): (u32, i32) = message.body().deserialize().unwrap();
                    format!("{member} {revision} {parent}")
                } else {
                    member
                };
                sink.lock().unwrap().push(detail);
            }
        });
    });

    let mut changed = spec();
    changed.icon = "mail-read".to_owned();
    changed.menu.push(item(9, "Later", true, None));
    icon.set(changed.clone());
    wait_until("two signals", || signals.lock().unwrap().len() >= 2);
    assert_eq!(*signals.lock().unwrap(), ["NewIcon", "LayoutUpdated 2 0"]);
    assert_eq!(item_property::<String>(&client, 8, "IconName"), "mail-read");
    let (revision, root) = layout(&client, 8, 0, -1);
    assert_eq!((revision, root.2.len()), (2, 5));

    changed.title = "Post".to_owned();
    changed.tooltip = "none".to_owned();
    icon.set(changed);
    wait_until("four signals", || signals.lock().unwrap().len() >= 4);
    assert_eq!(
        signals.lock().unwrap()[2..],
        ["NewTitle".to_owned(), "NewToolTip".to_owned()]
    );
    assert_eq!(layout(&client, 8, 0, -1).0, 2, "the menu did not change");

    // A click on an item the change removed is not heard.
    icon.set(TraySpec {
        menu: Vec::new(),
        ..spec()
    });
    wait_until("the menu to empty", || {
        layout(&client, 8, 0, -1).1.2.is_empty()
    });
    click(&client, 8, 4);
    std::thread::sleep(Duration::from_millis(100));
    assert_eq!(icon.reported.lock().unwrap().len(), 1);
    assert_eq!(icon.id, 8);
}

// ---------------------------------------------------------------- the window backend's table

#[test]
fn no_event_about_an_icon_follows_its_hide_and_changes_wake_its_thread_once() {
    use crate::events::{EventQueue, Polled};
    use crate::tray::{TrayEntry, TrayTable};

    let queue = EventQueue::new().unwrap();
    let table = TrayTable::default();
    let wanted = Arc::new(Mutex::new(spec()));
    let (wake, woken) = async_channel::bounded(1);
    table.insert(
        1,
        TrayEntry {
            wanted: wanted.clone(),
            wake,
        },
    );

    // Two changes before the thread looks: the latest is there, with one wake-up.
    let mut first = spec();
    first.title = "one".to_owned();
    let mut second = spec();
    second.title = "two".to_owned();
    table.update(1, &first);
    table.update(1, &second);
    assert_eq!(wanted.lock().unwrap().title, "two");
    assert_eq!(woken.len(), 1);
    table.update(2, &first); // no such icon: nothing happens

    table.report(&queue, 1, activated_event(1), "tray");
    table.report(&queue, 2, activated_event(2), "tray");
    assert!(table.remove(1));
    assert!(!table.remove(1));
    table.report(&queue, 1, activated_event(1), "tray");
    assert!(woken.is_closed(), "removing the icon ends its thread");

    let mut buffer = vec![0u8; 4096];
    let Polled::Written(length) = queue.poll(&mut buffer) else {
        panic!("no events");
    };
    assert_eq!(
        std::str::from_utf8(&buffer[..length]).unwrap(),
        "{\"tray\":1,\"type\":\"tray.activated\"}\n"
    );
    assert!(matches!(queue.poll(&mut buffer), Polled::Empty));
}
