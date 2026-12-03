# File dialogs (step P3.12b)

Open, save and folder dialogs from the desktop: on Linux, the FileChooser **portal** (`org.freedesktop.portal.FileChooser`, over the session D-Bus). The dialog is the desktop's own (GNOME's file chooser here), not drawn by the shim. A dialog never blocks the UI thread: it is asked for by a command and answered later by one event.

## Commands

| Operation | Fields | What it does |
|---|---|---|
| `dialog.open` | `id`, `kind`, `window`?, `title`?, `multiple`?, `filters`?, `folder`?, `name`? | Opens a dialog. Answered later by exactly one `dialog.result`. |
| `dialog.close` | `id` | Ends an open dialog: it goes away and reports `cancelled` (before this batch's `batch.done`). |
| `dialog.simulate` | `id`, `outcome`, `paths`?, `message`? | Ends an open dialog with this answer, as if the user had given it. On the headless backend this is the only way a dialog ends besides `dialog.close`; on the window backend it also closes the real dialog. |

**Fields of `dialog.open`:**

| Field | Kinds | Meaning |
|---|---|---|
| `id` | all | A dialog id: a series of its own, from 1, **only going up and never reused**, like window and widget ids. |
| `kind` | | `open_file`, `save_file` or `open_folder`. |
| `window` | all | The window the dialog belongs to (it opens over it, modal). Absent or `null`: no parent. Must exist (`unknown_window`). |
| `title` | all | At most 1 KiB. Empty or absent: the desktop's own title. |
| `multiple` | `open_file`, `open_folder` | Several may be chosen (default `false`). |
| `filters` | `open_file`, `save_file` | Up to 64 of `{"name": "Text", "patterns": ["*.txt", "*.md"]}`: 1 to 64 glob patterns each, names and patterns 1 to 256 bytes. No other field in a filter. |
| `folder` | all | An absolute path the dialog starts in. |
| `name` | `save_file` | The file name it suggests, without a `/`. |

A field that does not belong to the kind is refused (`bad_field`), as is a field no dialog has (`unknown_field`).

**Fields of `dialog.simulate`:** `outcome` is `chosen` (with `paths`: 1 to 1,024 absolute paths), `cancelled`, or `failed` (with an optional `message`; default `"simulated"`). `paths` only with `chosen`, `message` only with `failed`.

## The event

```json
{"type": "dialog.result", "dialog": 3, "outcome": "chosen", "paths": ["/home/me/notes.txt"]}
{"type": "dialog.result", "dialog": 3, "outcome": "cancelled", "paths": []}
{"type": "dialog.result", "dialog": 3, "outcome": "failed", "paths": [], "message": "the file chooser portal refused the dialog: ..."}
```

- **Exactly one per dialog** that `dialog.open` accepted, whatever ends it: the user, `dialog.close`, `dialog.simulate`, or a failure. Whoever ends the dialog first reports; the other is told nothing (a `dialog.close` that comes after the user already answered is refused with `unknown_dialog`, and the user's answer is the result).
- **`chosen`**: the user chose; `paths` are absolute, local, UTF-8, in the order the portal gave. For `save_file` it is the one path to write; the file may not exist yet, and the dialog has already asked the user about overwriting.
- **`cancelled`**: the user cancelled (or closed the dialog), or PHP ended it with `dialog.close`.
- **`failed`**: the dialog could not be shown or did not end normally: no session bus, no portal, the portal ended it another way (its response 2), an answer that could not be read, a chosen path that is not a local UTF-8 path (a JSON event carries text), or more paths than fit in one event (1 MiB). The `message` is for people and may be reworded. **A failure is never reported as a cancel**, and nothing else is tried instead (no other dialog program is started).
- A result is not about a window: it comes even after the dialog's window was destroyed.

## Errors

`unknown_dialog` (new): no open dialog has that id: never opened, or it has already reported. Also `id_reused`, `unknown_window`, `bad_field`, `missing_field`, `unknown_field`, and `limit` (more than **16** dialogs open at once). On a backend with no dialogs, `dialog.open` is refused with `backend`.

## How it works

- **Headless backend:** the dialog is recorded and shows nothing. It stays open until PHP sends `dialog.simulate` or `dialog.close`. This is what the tests use.
- **Window backend:** each dialog has a thread of its own (`raphp-dialog-<id>`) that talks to the portal over its own session-bus connection and waits for its answer; the UI thread only starts it. Before asking, the thread listens at the path the request will have (the `handle_token` rule of portal 0.9), so the answer cannot be missed; an older portal that puts the request elsewhere is followed there. **The answer is taken only from the portal (P8.4):** any client of the session bus can send a `Response` signal, so the thread looks up the portal's unique name first, listens only for signals from it and checks the sender again; the token in the path is random (16 hexadecimal digits), not the process id. With no portal on the bus the dialog fails with "the file chooser portal is not running".
- **Ending early:** `dialog.close` (or `dialog.simulate`) wakes the thread, which calls `Close` on the portal request, and the dialog goes away. A close that comes while the dialog is still being asked for is applied as soon as the portal has answered the request (asking is not cut short, because a call cut short could still open a dialog nobody would close).
- **The session bus:** read from `DBUS_SESSION_BUS_ADDRESS` (or `$XDG_RUNTIME_DIR/bus`) when the window backend starts. Only a `unix:` address is used; any other kind (`unixexec:`, which would start a program, `tcp:`, `autolaunch:`) makes every dialog fail with a message saying so.
- **When the UI ends** (`app.quit`, `raphp_shutdown`): open dialogs are closed and report nothing.

## The parent window

| Window system | What the portal is told | How |
|---|---|---|
| Wayland | `wayland:<handle>` | The UI thread exports the window through **xdg-foreign v2** over winit's own connection (one round trip to the compositor) and keeps the export until the dialog ends, its window is destroyed, or the UI ends, whichever is first. If the compositor has no xdg-foreign v2 or the export fails, the dialog opens with no parent. |
| X11 | `x11:<window id in hex>` | The window's X id. |

If the window is destroyed while its dialog is open, the export is withdrawn first; the dialog stays open, no longer attached, and still reports its result.

## Not done (limits)

- No `accept_label`, `choices` (extra combo boxes), MIME-type filters, `current_filter`, or `current_file` (save over an existing file); `SaveFiles` (several files into one folder) is not used.
- No message boxes: the portal has none; a message is a window of the application's own.
- The result's files are what the portal gives: in a sandbox (Flatpak) they can be paths under `/run/user/<uid>/doc/`, which work but are not the original paths.
- Only Linux, and only through the portal: with no portal running, every dialog fails (`failed`, with the reason).
