//! The look the shim draws with (plan P4.7, `docs/protocol/theme.md`): the colors of the base look and a font
//! family, set whole by PHP with `app.theme`. What a theme leaves out is the default, the light look of P3.8.

use serde_json::{Map, Value};
use tiny_skia::Color;

use crate::canvas::{Rgba, color};

/// The longest font family name accepted.
pub(crate) const MAX_FAMILY_BYTES: usize = 256;

/// Corner radius, border width and the padding inside a text input, in logical pixels (not themed yet).
pub(crate) const RADIUS: f32 = 4.0;
pub(crate) const BORDER: f32 = 1.0;
pub(crate) const INPUT_PADDING: f32 = 8.0;

/// The names of the colors, as `app.theme` takes them, in the order of [`Theme`]'s fields.
pub(crate) const COLOR_NAMES: [&str; 11] = [
    "background",
    "text",
    "text_disabled",
    "placeholder",
    "button",
    "button_hover",
    "button_pressed",
    "border",
    "border_hover",
    "accent",
    "track",
];

#[derive(Clone, Debug, PartialEq)]
pub(crate) struct Theme {
    /// A window's background, and the inside of text inputs, check boxes and menus.
    pub background: Color,
    pub text: Color,
    pub text_disabled: Color,
    /// The text shown in an empty text input.
    pub placeholder: Color,
    /// A button's face, and as it looks under the pointer and while held down.
    pub button: Color,
    pub button_hover: Color,
    pub button_pressed: Color,
    pub border: Color,
    pub border_hover: Color,
    /// The focus ring, a progress bar, a checked box, the selection, a focused input's border.
    pub accent: Color,
    /// The empty part of a progress bar.
    pub track: Color,
    /// The family of the windows' text; `None` is the system's sans-serif. The headless backend always uses its
    /// bundled font, so that its pictures are the same everywhere (D54).
    pub font_family: Option<String>,
}

fn rgb(red: u8, green: u8, blue: u8) -> Color {
    Color::from_rgba8(red, green, blue, 0xFF)
}

impl Default for Theme {
    fn default() -> Self {
        Self {
            background: rgb(0xFF, 0xFF, 0xFF),
            text: rgb(0x20, 0x20, 0x20),
            text_disabled: rgb(0x9A, 0x9A, 0x9A),
            placeholder: rgb(0x8A, 0x8A, 0x8A),
            button: rgb(0xE6, 0xE6, 0xE6),
            button_hover: rgb(0xD8, 0xD8, 0xD8),
            button_pressed: rgb(0xC4, 0xC4, 0xC4),
            border: rgb(0xB4, 0xB4, 0xB4),
            border_hover: rgb(0x80, 0x80, 0x80),
            accent: rgb(0x2D, 0x6C, 0xDF),
            track: rgb(0xDC, 0xDC, 0xDC),
            font_family: None,
        }
    }
}

impl Theme {
    fn color_mut(&mut self, name: &str) -> Option<&mut Color> {
        Some(match name {
            "background" => &mut self.background,
            "text" => &mut self.text,
            "text_disabled" => &mut self.text_disabled,
            "placeholder" => &mut self.placeholder,
            "button" => &mut self.button,
            "button_hover" => &mut self.button_hover,
            "button_pressed" => &mut self.button_pressed,
            "border" => &mut self.border,
            "border_hover" => &mut self.border_hover,
            "accent" => &mut self.accent,
            "track" => &mut self.track,
            _ => return None,
        })
    }

    /// The theme `app.theme` describes: the default, with the colors and the font family it names. The error says
    /// which color or field is wrong.
    pub(crate) fn from_command(
        colors: Option<&Value>,
        font_family: Option<&Value>,
    ) -> Result<Self, String> {
        let mut theme = Self::default();

        match colors {
            None | Some(Value::Null) => {}
            Some(Value::Object(map)) => theme.set_colors(map)?,
            Some(_) => {
                return Err(
                    "\"colors\" must be an object of color names and \"#RRGGBB\" or \"#RRGGBBAA\""
                        .to_owned(),
                );
            }
        }

        match font_family {
            None | Some(Value::Null) => {}
            Some(Value::String(family))
                if !family.trim().is_empty()
                    && family.len() <= MAX_FAMILY_BYTES
                    && !family.chars().any(char::is_control) =>
            {
                theme.font_family = Some(family.clone());
            }
            Some(_) => {
                return Err(format!(
                    "\"font_family\" must be a family name of 1 to {MAX_FAMILY_BYTES} bytes with no control characters, or null"
                ));
            }
        }

        Ok(theme)
    }

    fn set_colors(&mut self, map: &Map<String, Value>) -> Result<(), String> {
        for (name, value) in map {
            let shown: String = name.chars().take(32).collect();
            let Some(slot) = self.color_mut(name) else {
                return Err(format!(
                    "there is no theme color \"{shown}\" (the colors are {})",
                    COLOR_NAMES.join(", ")
                ));
            };
            let Some(Rgba {
                red,
                green,
                blue,
                alpha,
            }) = value.as_str().and_then(color)
            else {
                return Err(format!(
                    "the theme color \"{shown}\" must be \"#RRGGBB\" or \"#RRGGBBAA\""
                ));
            };
            *slot = Color::from_rgba8(red, green, blue, alpha);
        }

        Ok(())
    }
}
