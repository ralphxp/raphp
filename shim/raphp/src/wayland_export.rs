//! The Wayland parent of a dialog (plan P3.12b): a window is exported through xdg-foreign v2, and the handle the
//! compositor gives is what the portal is told (`wayland:<handle>`), so the dialog is put over that window.
//!
//! Everything here runs on the UI thread, over the connection winit already has, and every exported handle is
//! destroyed before its window and before the connection closes. That is why this is not left to a dialog's own
//! thread, which could still hold the window's surface after the window was gone (what rfd does, F64).

use std::collections::HashMap;
use std::ffi::c_void;

use wayland_backend::client::ObjectId;
use wayland_backend::sys::client::Backend;
use wayland_client::globals::{GlobalListContents, registry_queue_init};
use wayland_client::protocol::wl_registry::WlRegistry;
use wayland_client::protocol::wl_surface::WlSurface;
use wayland_client::{Connection, Dispatch, EventQueue, Proxy, QueueHandle};
use wayland_protocols::xdg::foreign::zv2::client::zxdg_exported_v2::{self, ZxdgExportedV2};
use wayland_protocols::xdg::foreign::zv2::client::zxdg_exporter_v2::ZxdgExporterV2;

/// The handles the compositor has sent, by the exported object they belong to.
#[derive(Default)]
struct State {
    handles: HashMap<ObjectId, String>,
}

/// An exported window: the handle text, and the object that keeps it valid until dropped.
pub(crate) struct Exported {
    object: ZxdgExportedV2,
    connection: Connection,
    pub handle: String,
}

impl Drop for Exported {
    fn drop(&mut self) {
        self.object.destroy();
        // Nothing else may be sent for a while: send this now.
        let _ = self.connection.flush();
    }
}

pub(crate) struct WaylandExporter {
    connection: Connection,
    queue: EventQueue<State>,
    exporter: ZxdgExporterV2,
    state: State,
}

impl WaylandExporter {
    /// Binds the exporter. `Err` when the compositor has no xdg-foreign v2 (then dialogs open without a parent).
    ///
    /// # Safety
    /// `display` must be the `wl_display` pointer of the connection the window loop uses, and stay valid until this
    /// value and every [`Exported`] it made are dropped (the window loop drops them before its connection closes).
    pub unsafe fn new(display: *mut c_void) -> Result<Self, String> {
        // SAFETY: forwarded from this function's contract.
        let backend = unsafe { Backend::from_foreign_display(display.cast()) };
        let connection = Connection::from_backend(backend);
        let (globals, queue) = registry_queue_init::<State>(&connection)
            .map_err(|error| format!("the compositor's globals could not be read: {error}"))?;
        let exporter = globals
            .bind::<ZxdgExporterV2, _, _>(&queue.handle(), 1..=1, ())
            .map_err(|error| format!("the compositor has no xdg-foreign v2: {error}"))?;

        Ok(Self {
            connection,
            queue,
            exporter,
            state: State::default(),
        })
    }

    /// Exports a window's surface and waits for its handle: one round trip to the compositor, on the UI thread.
    ///
    /// # Safety
    /// `surface` must be the live `wl_surface` of a window of the same connection, and the returned [`Exported`]
    /// must be dropped before that window is.
    pub unsafe fn export(&mut self, surface: *mut c_void) -> Result<Exported, String> {
        // SAFETY: forwarded from this function's contract.
        let id = unsafe { ObjectId::from_ptr(WlSurface::interface(), surface.cast()) }
            .map_err(|_| "the window's surface is not a wl_surface".to_owned())?;
        let surface = WlSurface::from_id(&self.connection, id)
            .map_err(|_| "the window's surface is not known to the connection".to_owned())?;

        let object = self
            .exporter
            .export_toplevel(&surface, &self.queue.handle(), ());
        // From here the object is destroyed whatever happens, by the drop of `exported`.
        let mut exported = Exported {
            handle: String::new(),
            object,
            connection: self.connection.clone(),
        };
        self.queue
            .roundtrip(&mut self.state)
            .map_err(|error| format!("the compositor did not answer the export: {error}"))?;
        exported.handle = self
            .state
            .handles
            .remove(&exported.object.id())
            .ok_or_else(|| "the compositor gave no handle for the window".to_owned())?;

        Ok(exported)
    }
}

impl Drop for WaylandExporter {
    fn drop(&mut self) {
        self.exporter.destroy();
        let _ = self.connection.flush();
    }
}

impl Dispatch<ZxdgExportedV2, ()> for State {
    fn event(
        state: &mut Self,
        proxy: &ZxdgExportedV2,
        event: zxdg_exported_v2::Event,
        _data: &(),
        _connection: &Connection,
        _queue: &QueueHandle<Self>,
    ) {
        if let zxdg_exported_v2::Event::Handle { handle } = event {
            state.handles.insert(proxy.id(), handle);
        }
    }
}

impl Dispatch<ZxdgExporterV2, ()> for State {
    fn event(
        _state: &mut Self,
        _proxy: &ZxdgExporterV2,
        _event: <ZxdgExporterV2 as Proxy>::Event,
        _data: &(),
        _connection: &Connection,
        _queue: &QueueHandle<Self>,
    ) {
    }
}

impl Dispatch<WlRegistry, GlobalListContents> for State {
    fn event(
        _state: &mut Self,
        _proxy: &WlRegistry,
        _event: <WlRegistry as Proxy>::Event,
        _data: &GlobalListContents,
        _connection: &Connection,
        _queue: &QueueHandle<Self>,
    ) {
    }
}
