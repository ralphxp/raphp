# Tray icon (step P3.12c)

An icon in the desktop's tray (the top bar on GNOME, the system tray on KDE), with a menu. On Linux it is a **StatusNotifierItem** with a `com.canonical.dbusmenu` menu, over the session D-Bus, shown by the desktop's **tray host** (a StatusNotifierWatcher). The menu is drawn by the desktop, not by the shim.

**The tray is optional.** Stock GNOME has no tray host; the AppIndicator extension adds one. Showing an icon never fails for lack of a host. PHP is told by a `tray.status` event whether the icon is `shown` or `unavailable`, and told again whenever that changes, such as when a host starts or stops later. An application should work without its tray icon.

## Commands

| Operation | Fields | What it does |
|---|---|---|
| `tray.show` | `id`, `icon`, `title`?, `tooltip`?, `menu`? | Shows an icon. Its first `tray.status` follows: on the headless backend before this batch's `batch.done`, on the window backend once the desktop has answered. |
| `tray.set` | `id`, `icon`?, `title`?, `tooltip`?, `menu`? | Changes the fields it names, each replaced whole (a new `menu` replaces the whole menu). The others stay. |
| `tray.hide` | `id` | Takes the icon away. **No event about it comes after this batch's `batch.done`.** |
| `tray.simulate` | `id`, `event`, `item`?, `status`?, `message`? | Sends an event about the icon as if the user or the desktop had caused it (both backends). |

**Fields:**

| Field | Meaning |
|---|---|
| `id` | A tray id: a series of its own, from 1, **only going up and never reused**, like the other ids. |
| `icon` | A name from the icon theme (`mail-unread`: letters, digits, `-`, `_`, `.`) or an **absolute path** to an image file (at most 4,096 bytes). Whether a path works is up to the host: GNOME's AppIndicator extension loads it as a file. |
| `title` | The icon's name for people (at most 1 KiB). The host shows it in its tooltip or settings. |
| `tooltip` | The text under the title in the tooltip (at most 1 KiB). |
| `menu` | Up to 64 entries, in order: `{"item": 3, "label": "Open", "enabled"?: true, "checked"?: null}` or `{"separator": true}`. `item` is PHP's id for the item, 1 to 1,000,000, unique in the menu; `label` at most 1 KiB, shown as it is (an `_` is not an access key); `checked` `true` or `false` makes it a check item, `null` or absent a plain one. No other field. An empty menu or none: the icon has no menu. |

**Fields of `tray.simulate`:**
- `event` is `activated`;
- or `menu` with an `item` that is in the menu and enabled (otherwise `bad_field`);
- or `status` with `status` `shown` or `unavailable` (and an optional `message`, default `"simulated"`).

A field that does not belong to the event is refused.

## Events

```json
{"type": "tray.status", "tray": 1, "status": "shown"}
{"type": "tray.status", "tray": 1, "status": "unavailable", "message": "no tray host is running (on GNOME, the AppIndicator extension is off)"}
{"type": "tray.activated", "tray": 1}
{"type": "tray.menu", "tray": 1, "item": 3}
```

- **`tray.status`**: after `tray.show`, and then each time it changes.
  - `shown`: a tray host took the icon.
  - `unavailable`: there is no host, the host refused the icon, the host went away, or there is no session bus. `message` is for people and may be reworded.
  - An icon that is `unavailable` stays registered with the shim: if a host starts later, it is shown and PHP is told.
- **`tray.activated`**: the icon's main action. **What the user does for it depends on the host**: on GNOME's AppIndicator extension a **double click** (a single left click opens the menu); on KDE a left click. Do not count on it alone: put what matters in the menu as well.
- **`tray.menu`**: the user chose an enabled item; `item` is its id.
  - A check item does not tick itself: PHP sends the menu again with the new `checked` (`tray.set`).
  - A choice made on a menu that a `tray.set` has since replaced is dropped if the item is no longer there.

## Errors

- `unknown_tray` (new): no icon has that id, because it was never shown or it was hidden.
- `limit`: more than **4** icons at once.
- Also `id_reused`, `bad_field`, `missing_field` (`icon` on `tray.show`) and `unknown_field`.

A missing tray host is never an error: it is a `tray.status`.

## How it works

- **Headless backend:** the model keeps the icon, which is shown nowhere. Its `tray.status` is `unavailable` with `"this backend shows no tray icons"`. `tray.simulate` drives it.
- **Window backend:** each icon has a thread of its own (`raphp-tray-<id>`) with its own session-bus connection.
  - The connection owns the name `org.kde.StatusNotifierItem-<pid>-<id>` and serves `/StatusNotifierItem` and `/MenuBar`.
  - It registers with `org.kde.StatusNotifierWatcher` if that name has an owner, and watches the name, so a host that starts or stops later is followed.
  - `tray.set` stores the new look and wakes the thread. The thread tells the host only what changed (`NewIcon`, `NewTitle`, `NewToolTip`, and `LayoutUpdated` with a new revision for the menu). Several changes before it looks are sent as one.
  - `tray.hide` (and the end of the UI) ends the thread. Its connection closes, the name is released, and the host drops the icon.
  - The guarantee that no event follows `tray.hide` is kept by a table: an event is passed on only while the icon is in it, under the same lock that `tray.hide` takes.
- **The session bus:** the same rule as for dialogs (`dialogs.md`): only a `unix:` address is used, so nothing is ever started.
- The middle button (`SecondaryActivate`), the scroll wheel over the icon and `ContextMenu` (used only by hosts with no D-Bus menus) are accepted and ignored.

## Not done (limits)

- No submenus, no icons in menu items, no radio items, no access keys, and no icon pixmaps: the icon is a theme name or a file.
- No attention state, overlay icon or animation (`Status` is always `Active`).
- No `ProvideXdgActivationToken`: a window that PHP raises from a tray action may not get the focus on Wayland.
- Only the StatusNotifierItem tray: the old X11 system-tray protocol (XEmbed) is not supported.
