//! The theme (plan P4.7): `app.theme` read whole, the model redrawing every window for a new theme and nothing for
//! the same one, the font family of the system renderer, and the desktop's light or dark setting read from a fake
//! Settings portal on a private bus.

use std::sync::{Arc, Mutex};

use serde_json::{Value, json};
use tiny_skia::Color;
use zbus::object_server::SignalEmitter;
use zbus::zvariant::{OwnedValue, Value as ZValue};

use crate::appearance::{self, scheme_name};
use crate::backend::HeadlessBackend;
use crate::config::Config;
use crate::diagnostics::Diagnostics;
use crate::events::Event;
use crate::model::Model;
use crate::protocol::parse_batch;
use crate::test_bus::PrivateBus;
use crate::text::TextRenderer;
use crate::theme::{COLOR_NAMES, Theme};

fn apply(model: &mut Model, commands: &Value) -> (crate::model::Outcome, Vec<String>) {
    let text = json!({"batch": 1, "commands": commands}).to_string();
    let mut events: Vec<Event> = Vec::new();
    let mut backend = HeadlessBackend::new(&Config::default(), Arc::default());
    let outcome = model.apply_batch(parse_batch(&text).unwrap(), &mut events, &mut backend);

    (
        outcome,
        events.into_iter().map(|event| event.json).collect(),
    )
}

fn errors(events: &[String]) -> Vec<&String> {
    events
        .iter()
        .filter(|json| json.contains("\"error\""))
        .collect()
}

fn theme(colors: Option<Value>, family: Option<Value>) -> Result<Theme, String> {
    Theme::from_command(colors.as_ref(), family.as_ref())
}

// ---------------------------------------------------------------- reading app.theme

#[test]
fn a_theme_with_nothing_in_it_is_the_default_light_look() {
    assert_eq!(theme(None, None).unwrap(), Theme::default());
    assert_eq!(
        theme(Some(Value::Null), Some(Value::Null)).unwrap(),
        Theme::default()
    );
    assert_eq!(
        Theme::default().background,
        Color::from_rgba8(0xFF, 0xFF, 0xFF, 0xFF)
    );
}

#[test]
fn the_colors_named_are_set_and_the_rest_are_the_defaults() {
    let read = theme(
        Some(json!({"background": "#102030", "accent": "#11223344"})),
        None,
    )
    .unwrap();

    assert_eq!(read.background, Color::from_rgba8(0x10, 0x20, 0x30, 0xFF));
    assert_eq!(read.accent, Color::from_rgba8(0x11, 0x22, 0x33, 0x44));
    assert_eq!(
        read.text,
        Theme::default().text,
        "a color left out is the default, not the last one set"
    );
}

#[test]
fn every_color_name_can_be_set() {
    let colors: serde_json::Map<String, Value> = COLOR_NAMES
        .iter()
        .map(|name| ((*name).to_owned(), json!("#010203")))
        .collect();
    let read = theme(Some(Value::Object(colors)), None).unwrap();
    let all = [
        read.background,
        read.text,
        read.text_disabled,
        read.placeholder,
        read.button,
        read.button_hover,
        read.button_pressed,
        read.border,
        read.border_hover,
        read.accent,
        read.track,
    ];

    assert!(
        all.iter()
            .all(|color| *color == Color::from_rgba8(1, 2, 3, 0xFF))
    );
}

#[test]
fn a_wrong_color_is_refused_naming_it() {
    for (colors, expected) in [
        (
            json!({"backgorund": "#000000"}),
            "there is no theme color \"backgorund\"",
        ),
        (json!({"text": "black"}), "the theme color \"text\" must be"),
        (
            json!({"text": "#12345"}),
            "the theme color \"text\" must be",
        ),
        (
            json!({"text": "#GGGGGG"}),
            "the theme color \"text\" must be",
        ),
        (json!({"text": 255}), "the theme color \"text\" must be"),
        (json!(["#000000"]), "\"colors\" must be an object"),
    ] {
        let error = theme(Some(colors), None).unwrap_err();
        assert!(error.starts_with(expected), "{error}");
    }
}

#[test]
fn a_font_family_is_a_short_name_with_no_control_characters() {
    assert_eq!(
        theme(None, Some(json!("Inter")))
            .unwrap()
            .font_family
            .as_deref(),
        Some("Inter")
    );
    assert_eq!(
        theme(None, Some(json!("x".repeat(256))))
            .unwrap()
            .font_family
            .map(|f| f.len()),
        Some(256)
    );
    for bad in [
        json!(""),
        json!("   "),
        json!("x".repeat(257)),
        json!("A\nB"),
        json!(12),
    ] {
        assert!(
            theme(None, Some(bad.clone())).is_err(),
            "{bad} was accepted"
        );
    }
}

#[test]
fn app_theme_is_a_command_with_only_its_two_fields() {
    let mut model = Model::new(Arc::new(Diagnostics::default()));

    let (_, events) = apply(
        &mut model,
        &json!([{"op": "app.theme", "colors": {"accent": "#FF0000"}, "font_family": "Inter", "size": 3}]),
    );
    assert!(
        events.iter().any(|json| json.contains("unknown_field")),
        "{events:?}"
    );

    let (_, events) = apply(
        &mut model,
        &json!([{"op": "app.theme", "colors": {"nope": "#FF0000"}}]),
    );
    assert!(
        events
            .iter()
            .any(|json| json.contains("bad_field") && json.contains("nope")),
        "{events:?}"
    );
    assert_eq!(
        *model.theme(),
        Theme::default(),
        "a refused theme changes nothing"
    );
}

// ---------------------------------------------------------------- the model

#[test]
fn a_new_theme_redraws_every_window_and_the_same_one_nothing() {
    let mut model = Model::new(Arc::new(Diagnostics::default()));
    apply(
        &mut model,
        &json!([{"op": "window.create", "id": 1}, {"op": "window.create", "id": 2}]),
    );
    let before = model.revision();

    let (outcome, events) = apply(
        &mut model,
        &json!([{"op": "app.theme", "colors": {"background": "#000000"}}]),
    );
    assert!(errors(&events).is_empty(), "{events:?}");
    assert_eq!(outcome.dirty, vec![1, 2]);
    assert!(outcome.theme);
    assert!(
        model.revision() > before,
        "layouts are worked out again (another font measures differently)"
    );
    assert_eq!(model.theme().background, Color::from_rgba8(0, 0, 0, 0xFF));

    let (outcome, _) = apply(
        &mut model,
        &json!([{"op": "app.theme", "colors": {"background": "#000000"}}]),
    );
    assert!(
        outcome.dirty.is_empty(),
        "the same theme again draws nothing"
    );
    assert!(!outcome.theme);

    let (outcome, _) = apply(&mut model, &json!([{"op": "app.theme"}]));
    assert_eq!(
        *model.theme(),
        Theme::default(),
        "a theme is set whole: an empty one is the default again"
    );
    assert!(outcome.theme);
}

#[test]
fn appearance_simulate_reports_the_setting_as_the_desktop_would() {
    let mut model = Model::new(Arc::new(Diagnostics::default()));

    let (_, events) = apply(
        &mut model,
        &json!([{"op": "appearance.simulate", "color_scheme": "dark"}]),
    );
    assert!(
        events.contains(
            &r#"{"available":true,"color_scheme":"dark","type":"appearance.changed"}"#.to_owned()
        ),
        "{events:?}"
    );

    let (_, events) = apply(
        &mut model,
        &json!([{"op": "appearance.simulate", "color_scheme": "sepia"}]),
    );
    assert!(
        events.iter().any(|json| json.contains("bad_field")),
        "{events:?}"
    );
}

// ---------------------------------------------------------------- the font family

#[test]
fn the_font_family_can_be_changed_and_given_back() {
    let renderer = TextRenderer::bundled_copy_for_tests();
    let original = renderer.family();

    renderer.set_family(Some("Some Other Family"));
    assert_eq!(renderer.family(), "Some Other Family");
    renderer.set_family(Some("A Third"));
    renderer.set_family(None);
    assert_eq!(
        renderer.family(),
        original,
        "None is the family it had before any theme"
    );
}

// ---------------------------------------------------------------- the desktop's setting

#[test]
fn the_portals_numbers_are_named() {
    assert_eq!(scheme_name(0), "no_preference");
    assert_eq!(scheme_name(1), "dark");
    assert_eq!(scheme_name(2), "light");
    assert_eq!(scheme_name(7), "no_preference");
}

struct FakeSettings {
    value: Arc<Mutex<u32>>,
    /// An older portal: no `ReadOne`, and `Read` wraps the value in one more variant.
    old: bool,
}

#[zbus::interface(name = "org.freedesktop.portal.Settings")]
impl FakeSettings {
    async fn read_one(&self, namespace: &str, key: &str) -> zbus::fdo::Result<OwnedValue> {
        if self.old {
            return Err(zbus::fdo::Error::UnknownMethod(
                "no ReadOne here".to_owned(),
            ));
        }
        self.value_of(namespace, key)
    }

    async fn read(&self, namespace: &str, key: &str) -> zbus::fdo::Result<OwnedValue> {
        let inner = self.value_of(namespace, key)?;
        OwnedValue::try_from(ZValue::Value(Box::new(ZValue::from(inner))))
            .map_err(|error| zbus::fdo::Error::Failed(error.to_string()))
    }

    #[zbus(signal)]
    async fn setting_changed(
        emitter: &SignalEmitter<'_>,
        namespace: &str,
        key: &str,
        value: ZValue<'_>,
    ) -> zbus::Result<()>;
}

impl FakeSettings {
    fn value_of(&self, namespace: &str, key: &str) -> zbus::fdo::Result<OwnedValue> {
        if namespace != appearance::NAMESPACE || key != appearance::KEY {
            return Err(zbus::fdo::Error::Failed("no such setting".to_owned()));
        }
        Ok(OwnedValue::from(*self.value.lock().unwrap()))
    }
}

fn fake_settings(bus: &PrivateBus, value: u32, old: bool) -> (zbus::Connection, Arc<Mutex<u32>>) {
    let shared = Arc::new(Mutex::new(value));
    let settings = FakeSettings {
        value: shared.clone(),
        old,
    };
    let connection = zbus::block_on(async {
        zbus::connection::Builder::address(bus.address.as_str())
            .unwrap()
            .name("org.freedesktop.portal.Desktop")
            .unwrap()
            .serve_at("/org/freedesktop/portal/desktop", settings)
            .unwrap()
            .build()
            .await
            .unwrap()
    });

    (connection, shared)
}

/// Runs the watcher on its own thread, collecting what it reports.
fn watch(
    address: String,
) -> (
    Arc<Mutex<Vec<String>>>,
    async_channel::Sender<()>,
    std::thread::JoinHandle<()>,
) {
    let seen = Arc::new(Mutex::new(Vec::new()));
    let (stop, stopped) = async_channel::bounded(1);
    let thread = std::thread::spawn({
        let seen = seen.clone();
        move || {
            let report = |event: Event| seen.lock().unwrap().push(event.json);
            zbus::block_on(appearance::watch(&address, &report, &stopped));
        }
    });

    (seen, stop, thread)
}

fn wait_for(seen: &Arc<Mutex<Vec<String>>>, count: usize) -> Vec<String> {
    let deadline = std::time::Instant::now() + std::time::Duration::from_secs(5);
    while seen.lock().unwrap().len() < count && std::time::Instant::now() < deadline {
        std::thread::sleep(std::time::Duration::from_millis(10));
    }
    seen.lock().unwrap().clone()
}

fn scheme_of(json: &str) -> String {
    let value: Value = serde_json::from_str(json).unwrap();
    assert_eq!(value["type"], "appearance.changed");
    value["color_scheme"].as_str().unwrap().to_owned()
}

#[test]
fn the_setting_is_read_at_once_and_each_change_is_reported() {
    let bus = PrivateBus::start();
    let (portal, value) = fake_settings(&bus, 2, false);
    let (seen, stop, thread) = watch(bus.address.clone());

    let first = wait_for(&seen, 1);
    assert_eq!(
        first.iter().map(|json| scheme_of(json)).collect::<Vec<_>>(),
        ["light"]
    );

    for (number, name) in [(1_u32, "dark"), (0, "no_preference"), (2, "light")] {
        *value.lock().unwrap() = number;
        zbus::block_on(async {
            let emitter = SignalEmitter::new(&portal, "/org/freedesktop/portal/desktop").unwrap();
            FakeSettings::setting_changed(
                &emitter,
                appearance::NAMESPACE,
                appearance::KEY,
                ZValue::from(number),
            )
            .await
            .unwrap();
            // Another setting of the same namespace, and another namespace: neither is the color scheme.
            FakeSettings::setting_changed(
                &emitter,
                appearance::NAMESPACE,
                "accent-color",
                ZValue::from(1_u32),
            )
            .await
            .unwrap();
            FakeSettings::setting_changed(
                &emitter,
                "org.gnome.desktop.interface",
                appearance::KEY,
                ZValue::from(1_u32),
            )
            .await
            .unwrap();
        });
        let count = seen.lock().unwrap().len(); // the lock is let go before waiting
        let all = wait_for(&seen, count + 1);
        assert_eq!(scheme_of(all.last().unwrap()), name);
    }
    std::thread::sleep(std::time::Duration::from_millis(100));
    let reported = seen.lock().unwrap().clone();
    assert_eq!(
        reported.len(),
        4,
        "only the color scheme is reported: {reported:?}"
    );

    drop(stop);
    thread.join().unwrap(); // dropping the stop ends the thread
}

#[test]
fn an_older_portal_is_read_through_read() {
    let bus = PrivateBus::start();
    let (_portal, _) = fake_settings(&bus, 1, true);
    let (seen, stop, thread) = watch(bus.address.clone());

    let first = wait_for(&seen, 1);
    assert_eq!(scheme_of(&first[0]), "dark");
    drop(stop);
    thread.join().unwrap();
}

#[test]
fn without_a_portal_the_setting_is_reported_unavailable_once() {
    let bus = PrivateBus::start(); // nothing on it
    let (seen, _stop, thread) = watch(bus.address.clone());

    thread.join().unwrap(); // it ends by itself
    let events = seen.lock().unwrap().clone();
    assert_eq!(events.len(), 1, "{events:?}");
    let value: Value = serde_json::from_str(&events[0]).unwrap();
    assert_eq!(value["color_scheme"], "no_preference");
    assert_eq!(value["available"], false);
    assert!(
        value["reason"]
            .as_str()
            .unwrap()
            .contains("does not answer"),
        "{value}"
    );
}

#[test]
fn without_a_session_bus_the_reason_is_reported() {
    use crate::events::{EventQueue, Polled};

    let events = Arc::new(EventQueue::new().unwrap());
    let watch = appearance::start(Err("no session bus".to_owned()), events.clone());
    std::thread::sleep(std::time::Duration::from_millis(100));
    drop(watch);

    let mut buffer = vec![0_u8; 4096];
    let Polled::Written(length) = events.poll(&mut buffer) else {
        panic!("no event");
    };
    let json = String::from_utf8_lossy(&buffer[..length]).into_owned();
    assert!(
        json.contains("\"available\":false") && json.contains("no session bus"),
        "{json}"
    );
    assert!(
        matches!(events.poll(&mut buffer), Polled::Empty),
        "one event only"
    );
}

#[test]
fn an_empty_headless_window_is_the_themes_background() {
    use crate::backend::{Backend, HeadlessShared};
    use crate::input::Interaction;

    let shared = Arc::new(HeadlessShared::default());
    let mut backend = HeadlessBackend::new(&Config::default(), shared.clone());
    let mut model = Model::new(Arc::new(Diagnostics::default()));
    let text = json!({"batch": 1, "commands": [
        {"op": "window.create", "id": 1, "width": 4, "height": 2},
        {"op": "app.theme", "colors": {"background": "#102030"}},
    ]})
    .to_string();
    model.apply_batch(
        parse_batch(&text).unwrap(),
        &mut Vec::<Event>::new(),
        &mut backend,
    );

    backend.draw(1, &model, &Interaction::new());

    let mut pixels = vec![0_u8; 4 * 2 * 4];
    assert_eq!(shared.read(1, &mut pixels), Some((4, 2, 32)));
    assert!(
        pixels
            .chunks(4)
            .all(|pixel| pixel == [0x10, 0x20, 0x30, 0xFF]),
        "{pixels:?}"
    );
}

/// P8.4: a `SettingChanged` signal from a client that is not the portal is not taken for the desktop's setting.
#[test]
fn a_setting_change_from_a_client_that_is_not_the_portal_is_ignored() {
    let bus = PrivateBus::start();
    let (_portal, _) = fake_settings(&bus, 2, false);
    let (seen, stop, thread) = watch(bus.address.clone());
    assert_eq!(scheme_of(&wait_for(&seen, 1)[0]), "light");

    let intruder = zbus::block_on(async {
        zbus::connection::Builder::address(bus.address.as_str())
            .unwrap()
            .build()
            .await
            .unwrap()
    });
    zbus::block_on(intruder.emit_signal(
        None::<()>,
        "/org/freedesktop/portal/desktop",
        "org.freedesktop.portal.Settings",
        "SettingChanged",
        &(appearance::NAMESPACE, appearance::KEY, ZValue::from(1_u32)),
    ))
    .unwrap();
    std::thread::sleep(std::time::Duration::from_millis(200));

    let reported = seen.lock().unwrap().clone(); // one lock, let go before asserting
    assert_eq!(reported.len(), 1, "{reported:?}");
    drop(stop);
    thread.join().unwrap();
}
