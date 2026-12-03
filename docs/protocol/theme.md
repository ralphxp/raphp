# Theme and the desktop's light or dark setting, plan P4.7

## In the shim

**`app.theme`** sets the **whole** theme the windows are drawn with: what it leaves out is the default (the light look of P3.8, `shim/raphp/src/theme.rs`).

```json
{"op": "app.theme", "colors": {"background": "#1E1E1E", "text": "#E6E6E6", "accent": "#4C8DF6"}, "font_family": "Inter"}
```

| Field | Value |
|---|---|
| `colors` | an object; each key one of `background`, `text`, `text_disabled`, `placeholder`, `button`, `button_hover`, `button_pressed`, `border`, `border_hover`, `accent`, `track`; each value `#RRGGBB` or `#RRGGBBAA`. An unknown name or a bad value refuses the command (`bad_field`, naming it) and changes nothing |
| `font_family` | a family name (1 to 256 bytes, no control characters), or `null` for the system's sans-serif |

A new theme redraws every window and the layouts are worked out again (another font measures differently); the same theme again draws nothing. The **window backend** makes `font_family` what "sans-serif" means for its system fonts (a family it does not have falls back like any missing font; `null` goes back to the system's own). The **headless backend** always uses its bundled font, so its pictures stay the same everywhere (D54); its colors do follow the theme, including an empty window's background.

Not themed: sizes (corner radius 4, border 1, text 14 px with 20 px lines, the widgets' own sizes). There is no per-widget text size yet, so the plan's "type scale" is not built.

**`appearance.changed`** `{color_scheme, available, reason?}` tells PHP what the desktop prefers: `dark`, `light` or `no_preference`. The **window backend** reads it from the Settings portal (`org.freedesktop.appearance` `color-scheme`; `ReadOne`, or `Read` on an older portal) when its loop starts, and reports each change the portal signals (`SettingChanged`). Only a `unix:` session bus is used and nothing is started (as for dialogs, F64). Without a portal or bus it reports once `{"color_scheme": "no_preference", "available": false, "reason": "..."}`. The headless backend reports nothing by itself.

**`appearance.simulate`** `{"color_scheme": "dark" | "light" | "no_preference"}` reports `appearance.changed` as the desktop would, on either backend: for tests and tools.

## In PHP

- `Raphp\Ui\Theme\Theme`: the eleven colors, `fontFamily` and `Spacing` (xsmall 4, small 8, medium 12, large 16, xlarge 24; for screens' `gap` and `padding`), checked when made. `new Theme()` is the light look (the shim's default values), `Theme::dark()` the dark one; both take named arguments for the tokens to change. `toCommand()` gives the `app.theme`.
- `ThemeMode`: `System` (the default), `Light`, `Dark`.
- `Application(themeMode:, lightTheme:, darkTheme:)` sends its theme before anything else. In `System` mode it follows `appearance.changed` (`dark` is dark; `light` and `no_preference` are light); `setThemeMode()` changes the mode at once. A change sends `app.theme` and renders every window again. `currentTheme()` returns a `CurrentTheme` holder to give to screens that read tokens (`$theme->get()->spacing->small`, colors for a canvas).

In `System` mode a window first appears light and turns dark when the desktop's answer arrives, a fraction of a second later; the answer is read when the window loop starts, so this is usually before the first frame, but it is not guaranteed.
