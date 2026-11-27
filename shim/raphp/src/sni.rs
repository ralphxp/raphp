//! A tray icon on D-Bus (plan P3.12c, `docs/protocol/tray.md`): a StatusNotifierItem with a `com.canonical.dbusmenu`
//! menu, served by our own code on zbus, as the file dialogs are (`portal.rs`).
//!
//! - one thread per icon, with a bus connection of its own, which owns the name
//!   `org.kde.StatusNotifierItem-<pid>-<tray>` and serves `/StatusNotifierItem` and `/MenuBar`;
//! - the icon is registered with the StatusNotifierWatcher if there is one, and again whenever one starts; PHP is
//!   told `shown` or `unavailable` each time that changes, and never gets an error for a missing tray host;
//! - the UI thread never waits: it stores the new look and wakes the thread, which tells the host what changed;
//! - the icon goes away when its thread ends (`tray.hide`, or the UI ending): the connection closes, its names
//!   are released, and the watcher drops the icon;
//! - nothing is ever started: only a `unix:` session bus address is used (`portal::session_address`).
//!
//! The item: <https://www.freedesktop.org/wiki/Specifications/StatusNotifierItem/StatusNotifierItem/>.
//! The menu: `com.canonical.dbusmenu`, version 3 (libdbusmenu's `dbus-menu.xml`).

use std::collections::HashMap;
use std::sync::{Arc, Mutex, PoisonError};

use futures_lite::StreamExt;
use futures_lite::future;
use zbus::object_server::SignalEmitter;
use zbus::zvariant::{ObjectPath, OwnedObjectPath, OwnedValue, Value};
use zbus::{Connection, fdo};

use crate::events::Event;
use crate::tray::{
    MAX_ITEM_ID, MenuEntry, TraySpec, TrayStatus, activated_event, menu_event, status_event,
};

pub(crate) const WATCHER: &str = "org.kde.StatusNotifierWatcher";
const WATCHER_PATH: &str = "/StatusNotifierWatcher";
const ITEM_PATH: &str = "/StatusNotifierItem";
const MENU_PATH: &str = "/MenuBar";

/// Sends an event about this icon to PHP (if the icon is still shown: `TrayTable::report`).
pub(crate) type Report = Arc<dyn Fn(Event) + Send + Sync>;

/// One icon for its thread.
pub(crate) struct TrayJob {
    pub id: u64,
    /// A `unix:` D-Bus address checked by `portal::session_address`, or why there is none.
    pub address: Result<String, String>,
    /// What the icon should look like; read again each time the thread is woken.
    pub wanted: Arc<Mutex<TraySpec>>,
    /// A message: look at `wanted` again. Closed: take the icon away.
    pub wake: async_channel::Receiver<()>,
    pub report: Report,
}

/// The name the icon's connection owns.
pub(crate) fn bus_name(tray: u64) -> String {
    format!("org.kde.StatusNotifierItem-{}-{tray}", std::process::id())
}

/// Shows the icon until the job's channel closes. Every outcome is told to PHP through `report`.
pub(crate) fn run(job: &TrayJob) {
    zbus::block_on(async {
        let address = match &job.address {
            Ok(address) => address.clone(),
            Err(reason) => {
                (job.report)(status_event(
                    job.id,
                    &TrayStatus::Unavailable(reason.clone()),
                ));
                return;
            }
        };
        if let Err(reason) = serve(job, &address).await {
            (job.report)(status_event(job.id, &TrayStatus::Unavailable(reason)));
        }
    });
}

/// What the item and the menu read; changed only by the icon's thread.
struct Shown {
    spec: TraySpec,
    /// The menu's layout revision, one up for each change of the menu.
    revision: u32,
}

async fn serve(job: &TrayJob, address: &str) -> Result<(), String> {
    let wanted = || {
        job.wanted
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .clone()
    };
    let shown = Arc::new(Mutex::new(Shown {
        spec: wanted(),
        revision: 1,
    }));
    let name = bus_name(job.id);

    let connection = zbus::connection::Builder::address(address)
        .map_err(|error| format!("the session bus address is not valid: {error}"))?
        .name(name.as_str())
        .map_err(|error| format!("the tray icon's bus name is not valid: {error}"))?
        .serve_at(
            ITEM_PATH,
            Item {
                tray: job.id,
                shown: shown.clone(),
                report: job.report.clone(),
            },
        )
        .map_err(|error| format!("cannot serve the tray icon: {error}"))?
        .serve_at(
            MENU_PATH,
            Menu {
                tray: job.id,
                shown: shown.clone(),
                report: job.report.clone(),
            },
        )
        .map_err(|error| format!("cannot serve the tray menu: {error}"))?
        .build()
        .await
        .map_err(|error| format!("cannot connect to the session bus: {error}"))?;

    // Watch for the tray host before looking for it, so that one starting in between is not missed.
    let bus = fdo::DBusProxy::new(&connection)
        .await
        .map_err(|error| format!("cannot talk to the session bus: {error}"))?;
    let mut owners = bus
        .receive_name_owner_changed_with_args(&[(0, WATCHER)])
        .await
        .map_err(|error| format!("cannot watch for a tray host: {error}"))?;

    let mut last = None;
    let mut tell = |status: TrayStatus| {
        if last.as_ref() != Some(&status) {
            (job.report)(status_event(job.id, &status));
            last = Some(status);
        }
    };

    let present = bus
        .name_has_owner(
            WATCHER
                .try_into()
                .map_err(|_| "bad watcher name".to_owned())?,
        )
        .await
        .unwrap_or(false);
    tell(if present {
        register(&connection, &name).await
    } else {
        no_host()
    });

    enum Next {
        Wake(bool),
        Owner(Option<fdo::NameOwnerChanged>),
    }

    loop {
        let next = future::or(async { Next::Wake(job.wake.recv().await.is_ok()) }, async {
            Next::Owner(owners.next().await)
        })
        .await;

        match next {
            // Hidden, or the UI ended: dropping the connection takes the icon away.
            Next::Wake(false) => return Ok(()),
            Next::Wake(true) => update(&connection, &shown, wanted()).await,
            Next::Owner(Some(change)) => {
                let started = change
                    .args()
                    .map(|args| args.new_owner().is_some())
                    .unwrap_or(false);
                tell(if started {
                    register(&connection, &name).await
                } else {
                    TrayStatus::Unavailable("the tray host went away".to_owned())
                });
            }
            Next::Owner(None) => {
                return Err("the session bus connection ended".to_owned());
            }
        }
    }
}

fn no_host() -> TrayStatus {
    TrayStatus::Unavailable(
        "no tray host is running (on GNOME, the AppIndicator extension is off)".to_owned(),
    )
}

async fn register(connection: &Connection, name: &str) -> TrayStatus {
    match connection
        .call_method(
            Some(WATCHER),
            WATCHER_PATH,
            Some(WATCHER),
            "RegisterStatusNotifierItem",
            &(name,),
        )
        .await
    {
        Ok(_) => TrayStatus::Shown,
        Err(error) => TrayStatus::Unavailable(format!("the tray host refused the icon: {error}")),
    }
}

/// Takes the new look and tells the host what changed. A signal that cannot be sent is let go: the host reads
/// the properties again on the next one.
async fn update(connection: &Connection, shown: &Arc<Mutex<Shown>>, spec: TraySpec) {
    let (old, revision) = {
        let mut shown = shown.lock().unwrap_or_else(PoisonError::into_inner);
        let old = std::mem::replace(&mut shown.spec, spec.clone());
        if old.menu != spec.menu {
            shown.revision = shown.revision.wrapping_add(1);
        }
        (old, shown.revision)
    };

    let Ok(item) = SignalEmitter::new(connection, ITEM_PATH) else {
        return;
    };
    if old.icon != spec.icon {
        let _ = Item::new_icon(&item).await;
    }
    if old.title != spec.title {
        let _ = Item::new_title(&item).await;
    }
    if old.tooltip != spec.tooltip {
        let _ = Item::new_tool_tip(&item).await;
    }
    if old.menu != spec.menu
        && let Ok(menu) = SignalEmitter::new(connection, MENU_PATH)
    {
        let _ = Menu::layout_updated(&menu, revision, 0).await;
    }
}

// ---------------------------------------------------------------- the item

type Pixmaps = Vec<(i32, i32, Vec<u8>)>;

struct Item {
    tray: u64,
    shown: Arc<Mutex<Shown>>,
    report: Report,
}

impl Item {
    fn spec<T>(&self, read: impl FnOnce(&TraySpec) -> T) -> T {
        read(
            &self
                .shown
                .lock()
                .unwrap_or_else(PoisonError::into_inner)
                .spec,
        )
    }
}

#[zbus::interface(name = "org.kde.StatusNotifierItem")]
impl Item {
    /// The primary action (GNOME's AppIndicator extension: a double click; KDE: a click).
    async fn activate(&self, _x: i32, _y: i32) {
        (self.report)(activated_event(self.tray));
    }

    /// The middle button: not passed on.
    async fn secondary_activate(&self, _x: i32, _y: i32) {}

    /// Asked only by hosts that cannot show a D-Bus menu: not supported.
    async fn context_menu(&self, _x: i32, _y: i32) {}

    async fn scroll(&self, _delta: i32, _orientation: String) {}

    #[zbus(property)]
    fn category(&self) -> &str {
        "ApplicationStatus"
    }

    #[zbus(property)]
    fn id(&self) -> String {
        format!("raphp-{}-{}", std::process::id(), self.tray)
    }

    #[zbus(property)]
    fn title(&self) -> String {
        self.spec(|spec| spec.title.clone())
    }

    #[zbus(property)]
    fn status(&self) -> &str {
        "Active"
    }

    #[zbus(property)]
    fn window_id(&self) -> i32 {
        0
    }

    #[zbus(property)]
    fn icon_name(&self) -> String {
        self.spec(|spec| spec.icon.clone())
    }

    #[zbus(property)]
    fn icon_pixmap(&self) -> Pixmaps {
        Vec::new()
    }

    #[zbus(property)]
    fn icon_theme_path(&self) -> &str {
        ""
    }

    #[zbus(property)]
    fn overlay_icon_name(&self) -> &str {
        ""
    }

    #[zbus(property)]
    fn overlay_icon_pixmap(&self) -> Pixmaps {
        Vec::new()
    }

    #[zbus(property)]
    fn attention_icon_name(&self) -> &str {
        ""
    }

    #[zbus(property)]
    fn attention_icon_pixmap(&self) -> Pixmaps {
        Vec::new()
    }

    #[zbus(property)]
    fn attention_movie_name(&self) -> &str {
        ""
    }

    /// (icon name, icon pixmaps, title, text): the tooltip is the text under the icon's title.
    #[zbus(property)]
    fn tool_tip(&self) -> (String, Pixmaps, String, String) {
        self.spec(|spec| {
            (
                String::new(),
                Vec::new(),
                spec.title.clone(),
                spec.tooltip.clone(),
            )
        })
    }

    /// False: the icon has a primary action of its own besides its menu.
    #[zbus(property)]
    fn item_is_menu(&self) -> bool {
        false
    }

    #[zbus(property)]
    fn menu(&self) -> OwnedObjectPath {
        ObjectPath::from_static_str_unchecked(MENU_PATH).into()
    }

    #[zbus(signal)]
    async fn new_title(emitter: &SignalEmitter<'_>) -> zbus::Result<()>;

    #[zbus(signal)]
    async fn new_icon(emitter: &SignalEmitter<'_>) -> zbus::Result<()>;

    #[zbus(signal)]
    async fn new_tool_tip(emitter: &SignalEmitter<'_>) -> zbus::Result<()>;
}

// ---------------------------------------------------------------- the menu

/// A menu id: an item's own id, or for a separator one above every item id. The root is 0.
fn menu_id(index: usize, entry: &MenuEntry) -> i32 {
    let id = match entry {
        MenuEntry::Item { item, .. } => *item,
        MenuEntry::Separator => MAX_ITEM_ID + 1 + index as u64,
    };
    i32::try_from(id).unwrap_or(i32::MAX)
}

/// An entry's properties as dbusmenu names them.
fn properties(entry: &MenuEntry) -> HashMap<String, OwnedValue> {
    let mut map = HashMap::new();
    let mut put = |key: &str, value: Value<'_>| {
        if let Ok(value) = OwnedValue::try_from(value) {
            map.insert(key.to_owned(), value);
        }
    };

    match entry {
        MenuEntry::Separator => put("type", Value::from("separator")),
        MenuEntry::Item {
            label,
            enabled,
            checked,
            ..
        } => {
            // An underscore marks an access key in a dbusmenu label; a literal one is doubled.
            put("label", Value::from(label.replace('_', "__")));
            put("enabled", Value::from(*enabled));
            if let Some(checked) = checked {
                put("toggle-type", Value::from("checkmark"));
                put("toggle-state", Value::from(i32::from(*checked)));
            }
        }
    }

    map
}

fn root_properties() -> HashMap<String, OwnedValue> {
    let mut map = HashMap::new();
    if let Ok(value) = OwnedValue::try_from(Value::from("submenu")) {
        map.insert("children-display".to_owned(), value);
    }
    map
}

/// Keeps only the asked-for properties; none asked for means all.
fn only(mut map: HashMap<String, OwnedValue>, names: &[String]) -> HashMap<String, OwnedValue> {
    if !names.is_empty() {
        map.retain(|key, _| names.contains(key));
    }
    map
}

type Layout = (i32, HashMap<String, OwnedValue>, Vec<OwnedValue>);

fn node(id: i32, properties: HashMap<String, OwnedValue>, children: Vec<OwnedValue>) -> Layout {
    (id, properties, children)
}

/// A layout node as a variant, as the children of a node are.
fn as_child(layout: Layout) -> Option<OwnedValue> {
    let (id, properties, children) = layout;
    let properties: HashMap<String, Value<'static>> = properties
        .into_iter()
        .map(|(key, value)| (key, Value::from(value)))
        .collect();
    let children: Vec<Value<'static>> = children.into_iter().map(Value::from).collect();

    OwnedValue::try_from(Value::from(zbus::zvariant::Structure::from((
        id, properties, children,
    ))))
    .ok()
}

struct Menu {
    tray: u64,
    shown: Arc<Mutex<Shown>>,
    report: Report,
}

impl Menu {
    fn entries(&self) -> (Vec<MenuEntry>, u32) {
        let shown = self.shown.lock().unwrap_or_else(PoisonError::into_inner);
        (shown.spec.menu.clone(), shown.revision)
    }

    fn find(entries: &[MenuEntry], id: i32) -> Option<(usize, &MenuEntry)> {
        entries
            .iter()
            .enumerate()
            .find(|(index, entry)| menu_id(*index, entry) == id)
    }

    /// A click on an item: told to PHP if the item is in the menu now and enabled.
    fn clicked(&self, id: i32, event: &str) {
        if event != "clicked" {
            return;
        }
        let (entries, _) = self.entries();
        if let Some((
            _,
            MenuEntry::Item {
                item,
                enabled: true,
                ..
            },
        )) = Self::find(&entries, id)
        {
            (self.report)(menu_event(self.tray, *item));
        }
    }
}

#[zbus::interface(name = "com.canonical.dbusmenu")]
impl Menu {
    #[zbus(out_args("revision", "layout"))]
    async fn get_layout(
        &self,
        parent_id: i32,
        recursion_depth: i32,
        property_names: Vec<String>,
    ) -> fdo::Result<(u32, Layout)> {
        let (entries, revision) = self.entries();

        if parent_id == 0 {
            let children = if recursion_depth == 0 {
                Vec::new()
            } else {
                entries
                    .iter()
                    .enumerate()
                    .filter_map(|(index, entry)| {
                        as_child(node(
                            menu_id(index, entry),
                            only(properties(entry), &property_names),
                            Vec::new(),
                        ))
                    })
                    .collect()
            };
            return Ok((
                revision,
                node(0, only(root_properties(), &property_names), children),
            ));
        }

        match Self::find(&entries, parent_id) {
            Some((_, entry)) => Ok((
                revision,
                node(
                    parent_id,
                    only(properties(entry), &property_names),
                    Vec::new(),
                ),
            )),
            None => Err(fdo::Error::InvalidArgs(format!("no menu item {parent_id}"))),
        }
    }

    async fn get_group_properties(
        &self,
        ids: Vec<i32>,
        property_names: Vec<String>,
    ) -> Vec<(i32, HashMap<String, OwnedValue>)> {
        let (entries, _) = self.entries();
        let mut found = Vec::new();
        if ids.is_empty() || ids.contains(&0) {
            found.push((0, only(root_properties(), &property_names)));
        }
        for (index, entry) in entries.iter().enumerate() {
            let id = menu_id(index, entry);
            if ids.is_empty() || ids.contains(&id) {
                found.push((id, only(properties(entry), &property_names)));
            }
        }
        found
    }

    async fn get_property(&self, id: i32, name: String) -> fdo::Result<OwnedValue> {
        let (entries, _) = self.entries();
        let map = if id == 0 {
            root_properties()
        } else {
            Self::find(&entries, id)
                .map(|(_, entry)| properties(entry))
                .ok_or_else(|| fdo::Error::InvalidArgs(format!("no menu item {id}")))?
        };
        map.get(&name)
            .and_then(|value| value.try_clone().ok())
            .ok_or_else(|| fdo::Error::InvalidArgs(format!("item {id} has no property {name}")))
    }

    async fn event(&self, id: i32, event_id: String, _data: OwnedValue, _timestamp: u32) {
        self.clicked(id, &event_id);
    }

    #[zbus(out_args("id_errors"))]
    async fn event_group(&self, events: Vec<(i32, String, OwnedValue, u32)>) -> Vec<i32> {
        let (entries, _) = self.entries();
        let mut errors = Vec::new();
        for (id, event_id, _, _) in events {
            if id != 0 && Self::find(&entries, id).is_none() {
                errors.push(id);
            } else {
                self.clicked(id, &event_id);
            }
        }
        errors
    }

    /// The menu never changes because it is about to be shown.
    async fn about_to_show(&self, _id: i32) -> bool {
        false
    }

    #[zbus(out_args("updates_needed", "id_errors"))]
    async fn about_to_show_group(&self, _ids: Vec<i32>) -> (Vec<i32>, Vec<i32>) {
        (Vec::new(), Vec::new())
    }

    #[zbus(property)]
    fn version(&self) -> u32 {
        3
    }

    #[zbus(property)]
    fn text_direction(&self) -> &str {
        "ltr"
    }

    #[zbus(property)]
    fn status(&self) -> &str {
        "normal"
    }

    #[zbus(property)]
    fn icon_theme_path(&self) -> Vec<String> {
        Vec::new()
    }

    #[zbus(signal)]
    async fn layout_updated(
        emitter: &SignalEmitter<'_>,
        revision: u32,
        parent: i32,
    ) -> zbus::Result<()>;
}
