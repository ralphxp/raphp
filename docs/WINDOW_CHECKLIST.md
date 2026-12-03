# The real-window checklist (plan P3.6)

This is the part of P3.6 that only you can do: a person looking at a real window on a real session. It takes about five minutes. Everything else about the window backend is tested by `make check` (with no window) and `make window-test` (which opens windows briefly, each test in its own process).

## Run it

```
make shim                      # once, if the library is not built
php examples/window-check/main.php
```

A window titled **Raphp window check** opens, showing a small form (a title, a text field with a Save button, a ticked checkbox, a progress bar at 60% and a greyed-out button). It does not react to the mouse yet: input is P3.9 and P3.10. The script prints every event the window system sends to the shim and writes them to a trace file (`/tmp/raphp-window-check-trace.jsonl`, or `--trace=PATH`). It ends when you click the window's close button, or after 180 seconds (`--seconds=N`).

## What to do, and what to write down

Tick each line; "yes/no" and what you saw is enough.

| # | Do | Expected | Result |
|---|---|---|---|
| 1 | Look at the window | It appeared, with the title "Raphp window check", about 480 by 320, showing the form described above. **Tell me if anything looks wrong**: text cut off, misaligned, blurry, or the wrong colors | y |
| 2 | **Leave it alone** until the script prints `>> idle measurement ended` (it waits for the window to settle, then measures 5 seconds; do not run builds or other heavy work meanwhile) | `PASS: no frame was drawn or asked for while idle` and a CPU figure. This is the hard criterion (F8). The CPU figure is recorded, not judged | ms of CPU in 5000 ms |
| 3 | Drag the title bar to move the window | It moves. (No event is expected: moving is not reported yet) | no even|
| 4 | Drag an edge or corner to resize | It resizes. `window.resized` lines print, the width and height in logical pixels | rsized|
| 5 | Maximize it, then restore it | Both work; `window.resized` events print for each |done |
| 6 | Click another window, then click this one again | `window.focus` prints `"focused":false`, then `true` | done|
| 7 | Minimize it (or hide it) for about 10 seconds, then bring it back | Nothing breaks. Record whether the counters in the trace (`kind":"counters"`) went up while it was hidden: this is **recorded, not pass or fail** (it depends on the compositor) | one|
| 8 | Move it to a monitor with a different scale, if you have one | `window.scale` prints | not yet |
| 9 | Click the window's **close button** | `window.close_requested` prints, the window closes, the script prints a summary and ends |done |
| 10 | The title bar: does it allow move, resize, maximize and close, and what does it look like? (GNOME/Wayland uses winit's own title bar.) A screenshot is welcome as evidence donly; its look is already accepted (D31) | | |

## Input (step P3.9): mouse, keyboard, scroll

After the window check above, or in the same run, try these. The window does not draw hover, pressed or focus states yet (that is P3.10), so most of what you do shows up **only as lines the script prints**; the list at the bottom does move when you turn the wheel.

| # | Do | Expected |
|---|---|---|
| I1 | Move the pointer over the Save button and over the text field | `pointer.move` lines (a few a second) with `target` the id of the widget under it: 5 for Save, 4 for the field, 6 for the checkbox, 8 for the disabled button |
| I2 | Click Save | `pointer.down`, `focus.changed` (widget 5), `pointer.up`, `click` (widget 5, button left) |
| I3 | Click the disabled button (`Disabled`) | `pointer.down` and `pointer.up` only: no `click`, no `focus.changed` |
| I4 | Right-click Save | `pointer.down`, `pointer.up`, `click` with button `right`, and no `focus.changed` |
| I5 | Press Tab a few times, then Shift+Tab | `focus.changed` only (no key line for Tab), visiting 4, 5, 6 and wrapping; Shift+Tab goes back |
| I6 | With Save focused, press Enter; then Space | `key.down`, `click` (button `keyboard`) for each; holding a key down clicks once |
| I7 | Type letters while the text field has the focus | `key.down` and `key.up` lines with `key` and `code`, `target` 4. (No text appears in the field yet: that is P3.11) |
| I8 | Turn the mouse wheel over the list at the bottom | The list moves. `scroll` lines with `view` 9 and `offset` growing to a limit and no further, going back when you turn the other way. **Tell me which way is "down"**: turning the wheel away from you should show earlier items |
| I9 | Turn the wheel over the title or the form (not the list) | `scroll` lines with `view` null and nothing moves |
| I10 | Close the window | as before |

Report what differs from "expected", and any line that surprised you.

## Core widgets, animation and the overlay (step P3.10)

The window check now also measures an animation, and the window draws how widgets react. Things to look at and do:

| # | Do | Expected |
|---|---|---|
| W1 | Move the pointer slowly over the Save button, off it, and over the checkbox and the text field | the button darkens gently (about a tenth of a second) and lightens when you leave; the checkbox border and the field border change a little. **Tell me if it is too much, too little, or flickers** |
| W2 | Press and hold the left button on Save, then let go | the button is darker while held |
| W3 | Press Tab until the text field and the buttons are focused in turn | a blue ring around the focused one (the field also has a blue border) |
| W4 | After the idle measurement, leave the window alone for the animation: the progress bar sweeps for 7 seconds | the script prints `animation ended: N frames in S s = R frames a second`. **R should be about your monitor's refresh rate and never above it.** Tell me R and your monitor's rate, and the CPU figure |
| W5 | **Right-click** anywhere in the window | a small menu appears where you clicked, above the form, with a shadow: "Menu item one" with a shortcut at the right, "Menu item two" with a check mark, a thin line, and a grey "Disabled item"; near an edge it moves in so that it stays inside the window |
| W6 | With the menu open, move over the form behind it and click on it | nothing behind reacts (no hover); the click closes the menu and does nothing else; the script prints `overlay.dismissed` with `outside_click` |
| W7 | Open the menu and press Escape | it closes; `overlay.dismissed` with `escape` |
| W8 | Open the menu, press Tab, then the Down and Up arrows | the focus moves between the two enabled items only (the grey one is skipped), by Tab and by the arrows |
| W9 | Open the menu, move over the items, then click "Menu item one" | the item under the pointer is lit and the grey one is not; the click prints `click` and then `overlay.dismissed` with `activated`, and the menu closes |
| W10 | Open the menu, focus an item with the arrow and press **Enter** (then again with Space) | same as W9: `click` with `button: keyboard`, then `overlay.dismissed` `activated` |
| W11 | Click the **Save** button | a dropdown ("Save  Ctrl+S", "Save as...", a line, "Quit  Ctrl+Q") opens directly under the button, at its left edge. Make the window short (drag its bottom edge up) so that the button is near the bottom and click again: the menu should open **above** the button instead |

## Text input and the input method (step P3.11)

The text field of the window ("Ada Lovelace") can now be edited. The script prints `text.changed` and `text.submitted` lines. This is also the spike for input methods on Wayland (P3.11a, R8), which only you can run: I need to know **which** input method you used and **what** happened.

| # | Do | Expected |
|---|---|---|
| T1 | Click in the text field and type a few letters, including one with an accent (`é`) | the letters appear at the caret; a `text.changed` line for each, with the whole `text`, a growing `revision`, and `caret` and `anchor` (bytes: `é` is two) |
| T2 | Use the arrow keys, Home, End; hold Shift with them; hold Ctrl with Left and Right; Backspace and Delete (also with Ctrl) | the caret moves; a blue selection appears with Shift; Ctrl jumps by word; Backspace removes the selection or one character (an accented letter or an emoji goes in one press) |
| T3 | Click and drag across the text; double-click a word | the dragged part is selected, also when the pointer leaves the field; the double-clicked word is selected |
| T4 | Select text, press Ctrl+C, then paste it in **another application** (an editor or the terminal); then copy something in that application and press Ctrl+V in the field | **Wayland: the text should travel between the applications.** Tell me if it does not |
| T5 | Type more than the field shows | the text slides left so that the caret stays in view, and back when you press Home |
| T6 | Press Enter in the field | a `text.submitted` line |
| T7 | Press Tab until the field is focused | all its text is selected |
| T8 | **Input method:** switch to an input method (IBus on GNOME: for example Japanese or Chinese, or a Compose or dead-key sequence such as the dead acute then `e`) and type | what you are composing appears at the caret **underlined**, the candidate list appears **next to the caret**, and committing puts the text in the field with a `text.changed`. **Tell me the input method, what you typed, and anything wrong (candidate list in the wrong place, nothing appearing, a crash)** |

## File dialogs (step P3.12b)

The desktop's own file chooser, through the portal. The window's heading shows each answer (`chosen: <paths>`, `cancelled`, `failed`), and each prints a `dialog.result` line. `make window-test` already showed, with nobody at the keyboard, that a dialog opens over its window on Wayland and on X11, stays open, and closes when PHP asks; what follows needs your eyes and hands.

| # | Do this | Expect |
|---|---|---|
| D1 | Click **Open...** | GNOME's file chooser opens **attached to the window** (centred over it, the window dimmed or behind it, moving with it if you drag the window), titled "Raphp: open files", with a filter list "Text files" and "Everything". **Say whether it is attached** |
| D2 | While it is open, click on the Raphp window | the window does not take input (the dialog is modal), but it is not frozen: it still redraws if you resize it |
| D3 | Choose **two** files (Ctrl+click) and press Open | one `dialog.result` with `outcome: chosen` and both paths; the heading shows them |
| D4 | Click **Open...** again and press **Cancel** (then once more and press **Escape**) | `outcome: cancelled`, `paths: []`, each time |
| D5 | Click **Save** and choose **Save as...** | a save dialog with the name `notes.txt` filled in. Type a name of a file that **exists** and press Save: GNOME asks whether to replace it. Answer Replace | `outcome: chosen` with that one path (nothing is written: the example only shows the path) |
| D6 | Click **Folder...**, pick a folder | `outcome: chosen` with the folder's path |
| D7 | Click **Open...** and, with the dialog open, close the **Raphp window** with its close button | the window closes and the script ends; the dialog closes with it (or at most a moment later). **Say if the dialog stays on screen** |

A file name with spaces or non-ASCII letters (D3) is worth one try: the path must arrive exactly as it is on disk.

## Tray icon (step P3.12c)

The window check also shows a tray icon (an "i" information icon) with a menu. **It needs the AppIndicator extension on**, which only you can switch (it is installed and off): `gnome-extensions enable appindicatorsupport@rgcjonas.gmail.com`, or the Extensions app. The heading shows what the tray says (`tray shown`, `tray unavailable: ...`, `tray: item N`, `tray: activated`); each also prints a line. With the extension off, `make window-test` already showed `unavailable` with the reason and the icon taken away cleanly.

| # | Do this | Expect |
|---|---|---|
| Y1 | With the extension **off**, start the check | the heading says `tray unavailable: no tray host is running (on GNOME, the AppIndicator extension is off)`; the window works as usual |
| Y2 | Leave the check running and switch the extension **on** | within a second or two the icon appears in the top bar and the heading says `tray shown`. **Say whether the icon appears** |
| Y3 | Hover the icon, then click it **once** (left) | the tooltip shows "Raphp window check" and "not checked"; the click opens the menu: "Say hello", "A check item" (not ticked), a greyed "A disabled item", a line, "Quit the window check" |
| Y4 | Choose "Say hello", then "A check item" (open the menu again to look), then try the greyed one | `tray.menu` with item 1, then item 2 and the item is **ticked** the next time the menu opens (the tooltip says "checked"); the greyed one does nothing |
| Y5 | **Double-click** the icon | `tray.activated` (on GNOME a double click is the icon's main action) |
| Y6 | Switch the extension **off** and on again while the check runs; then choose "Quit the window check" | off: the icon goes and the heading says `tray unavailable: the tray host went away`; on: it comes back with `tray shown`. Quit: the icon goes and the check ends |

## What to send back

- The ticked table (a line each is enough).
- The trace file.
- The compositor and session type (`echo $XDG_CURRENT_DESKTOP $XDG_SESSION_TYPE`) and, if you can, a run under the other one (X11 or Wayland): the backend supports both, but only one has been seen so far.
- Anything that looked wrong, even if you are not sure it is.

## What this does not check

The window shows nothing yet but white: layout and drawing are P3.7 and P3.8, and input events (mouse and keyboard) are P3.9. `make window-test` covers the shim with a real window open (first frame, an idle window, a change drawing a frame, a title change drawing none, a resize reported); the worker-spawn check (R17) with a real window open is `php/tests/Ui/Ffi/ShimWindowTest.php`, also run by `make window-test`.

## Result so far (your run of 2026-11-08, read from the trace and one screenshot)

GNOME on Wayland (the session this was run on; no X11 run yet). A run of 17 seconds.

| # | What the trace and screenshot show | Status |
|---|---|---|
| 1 | The window opened at 480 by 320, scale 1, with the title "Raphp window check", blank white (screenshot) | seen |
| 2 | Idle for 5.001 s: (requested, drawn) stayed (2, 2), **1 ms of CPU** (the shim's own check measured 6 and 15 ms in two other runs) | **PASS** (the hard criterion) |
| 3 | Move | not evidenced (moving sends no event, so a trace cannot show it) |
| 4, 5 | Resize by dragging, maximize and restore | **not evidenced**: the only `window.resized` in the trace is the first, 480 by 320 |
| 6 | Focus: lost at 3.2 s, regained at 10.7 s, lost at 11.9 s, regained at 15.4 s | seen |
| 7 | Minimize or hide for 10 seconds | not evidenced |
| 8 | A monitor with another scale | not applicable (one `window.scale`, 1) |
| 9 | Close button: `window.close_requested` arrived, the shim destroyed the window, the script ended | seen |
| 10 | The title bar has minimize, maximize and close buttons and looks as accepted in D31 (screenshot) | seen |

**One observation to record:** `frames_drawn` went from 2 to 3 at about 12 s and to 4 at about 16 s while `redraws_requested` stayed 2. Those are frames the window system asked for itself (they came next to focus changes, which repaint the window's title bar), not frames the shim asked for. So the counters can show more frames drawn than requested after the user touches the window; the idle criterion is about an undisturbed window, and that passed. Whether they are also what a minimized window gets is item 7, still open.

**Still to do from you (about a minute):** run it again and, within the first 20 seconds after the idle part, drag an edge to resize it, maximize and restore it, and minimize it for ten seconds. That checks the path from the user's drag to the `window.resized` event, which the automated tests cannot exercise (they ask for a size from PHP; the drag is the window system's own event). A run under X11, if you have one, would answer the other session type.

## Second run (2026-11-08, read from the console output you pasted; its trace file was not where I could read it)

| # | What the output shows | Status |
|---|---|---|
| 2 | **Not a valid measurement.** The idle measurement started at counters `[0,0]` and the window's first events (`batch.done`, `window.scale`, `window.resized`, `window.focus`) arrived after it had started: the window took more than 4 seconds to appear, probably because a build I was running was using the machine (83 ms of CPU against 1 ms in the first run). The script assumed 4 seconds, so it measured the window opening, and printed FAIL. The script now waits for the window to settle first. The first run, on a quiet machine, passed | **to be repeated** |
| 4 | Dragging the bottom edge gave 24 `window.resized` events, the height going 320, 324 ... 382 and back to 312, the width staying 480: the reported size follows the drag step by step | **seen** (vertical drag only) |
| 5 | Maximize reported 1920 by 1016 (a 1920 by 1080 screen less the bars); restore reported 480 by 312, the last size before maximizing | **seen** |
| 6 | 14 focus events, alternating | seen |
| 4, 7 | Dragging **horizontally**, the **smallest size** the window allows, and **minimize**: not in the output (the counters during a minimize were in the trace, which I could not read) | not evidenced |
| end | 25 redraws requested (1 first frame + 24 resizes), 37 frames drawn: 12 frames came from the window system itself, next to focus changes | as expected |

Still wanted: one more run on a quiet machine, with a horizontal drag, the window made as small as it goes, and a minimize of ten seconds. If the trace file is somewhere else (the script prints its path at the end), tell me where.

## hello-gui (P4.8, the live done-when)

Run `make shim && php examples/hello-gui/main.php --slow` (and once without `--slow` on a big folder, such as your home). About three minutes.

| # | Do | Expect | Status |
|---|---|---|---|
| H1 | Press Scan | The bar sweeps, the counts climb, the path being scanned changes; the window can be moved, resized and typed into while it runs | |
| H2 | Let a scan end | "Done in N s. Largest file: ..." and the counts stop | |
| H3 | Scan, then Cancel half way | "Cancelled. The counts are as far as the scan got." at once | |
| H4 | Scan, then "Crash the worker" | "The worker crashed in the middle of the scan...", then within about a second "A new worker is running. The window never closed." with a new process number; the window stays open throughout | partly seen 2026-12-01: in my 6-second smoke run "Crash the worker" was clicked; the log shows the crash, a restart after 0.2 s and the new worker ready 0.4 s later, the window up |
| H5 | Scan again after H4 | It works, on the new worker | |
| H6 | Type a path and press Enter; type a path that does not exist | Enter scans; a wrong path says "not a folder that can be read" | |
| H7 | Close the window | The program ends at once (exit code 0); no worker process is left (`pgrep -f hello-gui`) | |
| H8 | Switch the desktop between light and dark (GNOME Settings, Appearance) while it runs | The window follows (P4.7) | |

