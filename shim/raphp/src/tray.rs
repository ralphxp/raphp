//! The tray icon (plan P3.12c, `docs/protocol/tray.md`): what PHP asks for, what it is told back, and the table of
//! the icons the window backend shows.
//!
//! A tray icon is optional: it needs a tray host on the desktop (a StatusNotifierWatcher; on GNOME, the
//! AppIndicator extension). Asking for one never fails because there is no host: PHP is told by a `tray.status`
//! event whether the icon is `shown` or `unavailable`, and told again whenever that changes (a host that starts or
//! stops later). The model keeps what each icon looks like; the backend shows it. The headless backend shows none
//! and says so; the window backend serves it over D-Bus on a thread of its own (`sni.rs`).

use std::collections::{BTreeMap, BTreeSet};
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};

use serde_json::{Value, json};

use crate::events::{Event, EventQueue};

/// How many tray icons may be shown at once (my number: an application has one).
pub(crate) const MAX_TRAYS: usize = 4;
/// Items and separators of one menu.
pub(crate) const MAX_MENU_ENTRIES: usize = 64;
/// The largest item id: item ids are D-Bus menu ids (32-bit), and the ones above this are the separators'.
pub(crate) const MAX_ITEM_ID: u64 = 1_000_000;
/// A title, tooltip or label.
pub(crate) const MAX_TRAY_TEXT: usize = 1024;
/// An icon: a name from the icon theme, or an absolute path (Linux's PATH_MAX).
pub(crate) const MAX_ICON: usize = 4096;

#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) enum MenuEntry {
    Item {
        /// PHP's id for the item, 1 to [`MAX_ITEM_ID`], unique in its menu: the `item` of `tray.menu`.
        item: u64,
        label: String,
        enabled: bool,
        /// `None`: not a check item.
        checked: Option<bool>,
    },
    Separator,
}

/// What a tray icon looks like.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub(crate) struct TraySpec {
    /// A name from the icon theme (`mail-unread`) or an absolute path to an image file.
    pub icon: String,
    pub title: String,
    pub tooltip: String,
    /// Empty: no menu.
    pub menu: Vec<MenuEntry>,
}

impl TraySpec {
    /// Whether an item with this id is in the menu and can be chosen.
    pub fn can_choose(&self, item: u64) -> bool {
        self.menu.iter().any(
            |entry| matches!(entry, MenuEntry::Item { item: id, enabled: true, .. } if *id == item),
        )
    }
}

/// What `tray.set` changes: the fields it names, each replaced whole.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub(crate) struct TrayChange {
    pub icon: Option<String>,
    pub title: Option<String>,
    pub tooltip: Option<String>,
    pub menu: Option<Vec<MenuEntry>>,
}

impl TrayChange {
    pub fn apply(self, spec: &mut TraySpec) {
        if let Some(icon) = self.icon {
            spec.icon = icon;
        }
        if let Some(title) = self.title {
            spec.title = title;
        }
        if let Some(tooltip) = self.tooltip {
            spec.tooltip = tooltip;
        }
        if let Some(menu) = self.menu {
            spec.menu = menu;
        }
    }
}

/// Whether the desktop shows the icon.
#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) enum TrayStatus {
    /// A tray host took the icon.
    Shown,
    /// No tray host, or it refused the icon, or the bus could not be reached. The text is for people.
    Unavailable(String),
}

/// What `tray.simulate` pretends happened.
#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) enum TraySimulated {
    Activated,
    Menu(u64),
    Status(TrayStatus),
}

/// Checks an icon: a theme name of plain characters, or an absolute path.
pub(crate) fn parse_icon(icon: &str) -> Result<String, String> {
    let plain = !icon.is_empty()
        && icon
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '-' | '_' | '.'));
    let path = icon.starts_with('/') && !icon.contains('\0');
    if !plain && !path {
        return Err(
            "\"icon\" must be an icon name (letters, digits, \"-\", \"_\", \".\") or an absolute path"
                .to_owned(),
        );
    }

    Ok(icon.to_owned())
}

/// Reads a menu: an array of `{"item", "label", "enabled"?, "checked"?}` and `{"separator": true}`.
pub(crate) fn parse_menu(value: &Value) -> Result<Vec<MenuEntry>, String> {
    let Value::Array(entries) = value else {
        return Err("\"menu\" must be an array".to_owned());
    };
    if entries.len() > MAX_MENU_ENTRIES {
        return Err(format!("a menu has at most {MAX_MENU_ENTRIES} entries"));
    }

    let mut seen = BTreeSet::new();
    entries
        .iter()
        .enumerate()
        .map(|(index, entry)| {
            let Value::Object(map) = entry else {
                return Err(format!("menu[{index}] must be an object"));
            };

            if map.contains_key("separator") {
                if map.get("separator") != Some(&Value::Bool(true)) || map.len() != 1 {
                    return Err(format!(
                        "menu[{index}]: a separator is {{\"separator\": true}} and nothing else"
                    ));
                }
                return Ok(MenuEntry::Separator);
            }

            if let Some(other) = map
                .keys()
                .find(|key| !matches!(key.as_str(), "item" | "label" | "enabled" | "checked"))
            {
                return Err(format!(
                    "menu[{index}] has a field \"{}\" a menu item does not have",
                    other.chars().take(64).collect::<String>()
                ));
            }
            let item = match map.get("item").and_then(Value::as_u64) {
                Some(item) if (1..=MAX_ITEM_ID).contains(&item) => item,
                _ => {
                    return Err(format!(
                        "menu[{index}] needs an \"item\" id from 1 to {MAX_ITEM_ID}"
                    ));
                }
            };
            if !seen.insert(item) {
                return Err(format!(
                    "menu[{index}]: the item id {item} is used twice in this menu"
                ));
            }
            let label = match map.get("label") {
                Some(Value::String(label)) if label.len() <= MAX_TRAY_TEXT => label.clone(),
                _ => {
                    return Err(format!(
                        "menu[{index}] needs a \"label\" of at most {MAX_TRAY_TEXT} bytes"
                    ));
                }
            };
            let enabled = match map.get("enabled") {
                None => true,
                Some(Value::Bool(flag)) => *flag,
                Some(_) => return Err(format!("menu[{index}]: \"enabled\" must be true or false")),
            };
            let checked = match map.get("checked") {
                None | Some(Value::Null) => None,
                Some(Value::Bool(flag)) => Some(*flag),
                Some(_) => {
                    return Err(format!(
                        "menu[{index}]: \"checked\" must be true, false or null"
                    ));
                }
            };

            Ok(MenuEntry::Item {
                item,
                label,
                enabled,
                checked,
            })
        })
        .collect()
}

/// Reads what `tray.simulate` pretends: `event` is `activated`, `menu` (with `item`) or `status` (with `status`,
/// and `message` when it is `unavailable`). The error is the message of a `bad_field`.
pub(crate) fn parse_simulated(
    event: &str,
    item: Option<u64>,
    status: Option<String>,
    message: Option<String>,
) -> Result<TraySimulated, String> {
    let only = |allowed: [bool; 3]| -> Result<(), String> {
        let [item_ok, status_ok, message_ok] = allowed;
        if item.is_some() && !item_ok {
            return Err("\"item\" is only for a menu event".to_owned());
        }
        if status.is_some() && !status_ok {
            return Err("\"status\" is only for a status event".to_owned());
        }
        if message.is_some() && !message_ok {
            return Err("\"message\" is only for an unavailable status".to_owned());
        }
        Ok(())
    };

    match event {
        "activated" => {
            only([false, false, false])?;
            Ok(TraySimulated::Activated)
        }
        "menu" => {
            only([true, false, false])?;
            item.map(TraySimulated::Menu)
                .ok_or_else(|| "a menu event needs an \"item\"".to_owned())
        }
        "status" => match status.as_deref() {
            Some("shown") => {
                only([false, true, false])?;
                Ok(TraySimulated::Status(TrayStatus::Shown))
            }
            Some("unavailable") => {
                only([false, true, true])?;
                Ok(TraySimulated::Status(TrayStatus::Unavailable(
                    message.unwrap_or_else(|| "simulated".to_owned()),
                )))
            }
            _ => Err("a status event needs \"status\": \"shown\" or \"unavailable\"".to_owned()),
        },
        other => Err(format!(
            "\"event\" must be \"activated\", \"menu\" or \"status\", not \"{}\"",
            other.chars().take(64).collect::<String>()
        )),
    }
}

pub(crate) fn status_event(tray: u64, status: &TrayStatus) -> Event {
    let body = match status {
        TrayStatus::Shown => json!({"type": "tray.status", "tray": tray, "status": "shown"}),
        TrayStatus::Unavailable(message) => json!({
            "type": "tray.status", "tray": tray, "status": "unavailable",
            "message": message.chars().take(1024).collect::<String>(),
        }),
    };

    Event::discrete(body.to_string())
}

/// The icon was activated (on GNOME: double-clicked; on KDE: clicked).
pub(crate) fn activated_event(tray: u64) -> Event {
    Event::discrete(json!({"type": "tray.activated", "tray": tray}).to_string())
}

/// A menu item was chosen.
pub(crate) fn menu_event(tray: u64, item: u64) -> Event {
    Event::discrete(json!({"type": "tray.menu", "tray": tray, "item": item}).to_string())
}

/// One shown icon of the window backend: what it should look like now, and the wake-up of its thread.
pub(crate) struct TrayEntry {
    /// Written by the UI thread, read by the icon's thread when woken.
    pub wanted: Arc<Mutex<TraySpec>>,
    /// Holds one wake-up; a full channel already has one. Dropping it ends the thread, which takes the icon away.
    pub wake: async_channel::Sender<()>,
}

/// The icons the window backend shows, shared with their threads. An event about an icon is pushed while the
/// table is locked and only if the icon is still in it, so that after `tray.hide` no event about it can follow
/// that command's `batch.done`.
#[derive(Default)]
pub(crate) struct TrayTable {
    open: Mutex<BTreeMap<u64, TrayEntry>>,
}

impl TrayTable {
    pub fn insert(&self, id: u64, entry: TrayEntry) {
        self.lock().insert(id, entry);
    }

    /// Stores the new look and wakes the thread (once, however many changes come before it looks).
    pub fn update(&self, id: u64, spec: &TraySpec) {
        if let Some(entry) = self.lock().get(&id) {
            *entry.wanted.lock().unwrap_or_else(PoisonError::into_inner) = spec.clone();
            let _ = entry.wake.try_send(());
        }
    }

    pub fn remove(&self, id: u64) -> bool {
        self.lock().remove(&id).is_some()
    }

    pub fn remove_all(&self) {
        drop(std::mem::take(&mut *self.lock()));
    }

    /// Pushes an event about icon `id` if it is still shown. May wait for PHP to read when the queue is full, as
    /// every producer does.
    pub fn report(&self, events: &EventQueue, id: u64, event: Event, what: &str) {
        let open = self.lock();
        if open.contains_key(&id) {
            let _ = events.push_or_report(event, what);
        }
    }

    fn lock(&self) -> MutexGuard<'_, BTreeMap<u64, TrayEntry>> {
        self.open.lock().unwrap_or_else(PoisonError::into_inner)
    }
}
