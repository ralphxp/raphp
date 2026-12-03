//! `libraphp`, the native shim (FRAMEWORK 7). PHP loads it through FFI and talks to it only through the
//! functions in [`abi`]; the contract is written down in `docs/protocol/shim-abi.md`.
//!
//! Rules that hold for the whole crate:
//! - **Nothing unwinds across the C boundary.** Every `extern "C"` function runs under `catch_unwind`.
//! - **The shim never aborts its process** (`panic = "abort"` is not used, and a test enforces it).
//! - **The UI thread never calls PHP.**

mod abi;
mod appearance;
mod backend;
mod canvas;
mod clipboard;
mod clock;
mod config;
mod diagnostics;
mod dialog;
mod draw;
mod edit;
#[allow(
    dead_code,
    reason = "the producers are the backends of steps P3.4 and P3.6; until then only the tests and the test-hooks build create events. Remove this when they exist."
)]
mod events;
mod health;
mod input;
#[allow(
    dead_code,
    reason = "drawing (step P3.8) is the user of layout; until then only the tests are. Remove this when it exists."
)]
mod layout;
mod model;
mod portal;
mod protocol;
mod shim;
mod sni;
mod status;
mod surface;
mod text;
mod theme;
mod tray;
mod ui_thread;
mod wayland_export;
mod window;

pub use abi::{
    raphp_abi_version, raphp_diagnostics, raphp_event_fd, raphp_headless_advance,
    raphp_headless_frame, raphp_init, raphp_last_error, raphp_max_event_bytes,
    raphp_next_event_size, raphp_poll, raphp_send, raphp_shutdown,
};
pub use shim::RaphpShim;
pub use status::RaphpStatus;

#[cfg(test)]
mod backend_tests;
#[cfg(test)]
mod canvas_tests;
#[cfg(test)]
mod contract_tests;
#[cfg(test)]
mod dialog_tests;
#[cfg(test)]
mod draw_tests;
#[cfg(test)]
mod edit_tests;
#[cfg(test)]
mod event_tests;
#[cfg(test)]
mod headless_tests;
#[cfg(test)]
mod input_tests;
#[cfg(test)]
mod layout_tests;
#[cfg(test)]
mod model_tests;
#[cfg(test)]
mod test_bus;
#[cfg(test)]
mod tests;
#[cfg(test)]
mod text_input_tests;
#[cfg(test)]
mod theme_tests;
#[cfg(test)]
mod tray_tests;
#[cfg(test)]
mod window_tests;

/// The guard, reachable from the tests with any closure.
#[cfg(test)]
pub(crate) use abi::guarded as abi_test_guard;
