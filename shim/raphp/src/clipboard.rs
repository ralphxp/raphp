//! The clipboard the text inputs copy to and paste from (plan P3.11b).
//!
//! The interaction state owns one clipboard through this trait. The in-memory one is what the headless backend and the
//! tests use: copy and paste work inside the shim, and a test can look at what was copied. The window backend puts the
//! system clipboard behind the same trait where it can (`docs/protocol/text-input.md` says which systems).

/// Text on a clipboard.
pub(crate) trait Clipboard {
    /// What is on the clipboard, if there is text on it.
    fn get(&mut self) -> Option<String>;

    fn set(&mut self, text: &str);
}

/// A clipboard in the shim's own memory.
#[derive(Default)]
pub(crate) struct MemoryClipboard {
    text: Option<String>,
}

impl Clipboard for MemoryClipboard {
    fn get(&mut self) -> Option<String> {
        self.text.clone()
    }

    fn set(&mut self, text: &str) {
        self.text = Some(text.to_owned());
    }
}

/// The system clipboard on Wayland, through the connection winit already has to the compositor. GNOME offers no
/// data-control protocol, so this is the route that works there (F7).
pub(crate) struct WaylandClipboard(smithay_clipboard::Clipboard);

impl WaylandClipboard {
    /// # Safety
    /// `display` must be the `wl_display` pointer of the connection the window loop uses, and stay valid until this
    /// value is dropped (the window loop drops it before its connection closes).
    pub unsafe fn new(display: *mut std::ffi::c_void) -> Self {
        // SAFETY: forwarded from this function's contract.
        Self(unsafe { smithay_clipboard::Clipboard::new(display) })
    }
}

impl Clipboard for WaylandClipboard {
    fn get(&mut self) -> Option<String> {
        self.0.load().ok()
    }

    fn set(&mut self, text: &str) {
        self.0.store(text.to_owned());
    }
}

/// A clipboard on a thread of its own, which a paste waits for only so long (P8.4).
///
/// Reading the system clipboard asks the program that owns it to write the text into a pipe, and smithay-clipboard
/// waits for that answer without a deadline: an owner that never closes the pipe would freeze the UI thread on a
/// paste. Here the UI thread waits at most `deadline`; a paste that does not come in time pastes nothing, and while it
/// is still pending, later pastes paste nothing at once instead of waiting again. A copy is handed to the thread and
/// never waited for.
///
/// What this does not bound: smithay-clipboard reads the pipe until it ends, into memory, however much comes (a
/// replacement of that crate would; recorded for decision).
pub(crate) struct TimedClipboard {
    requests: Option<std::sync::mpsc::Sender<Request>>,
    answers: std::sync::mpsc::Receiver<Option<String>>,
    /// The thread says when it let the clipboard go.
    finished: std::sync::mpsc::Receiver<()>,
    deadline: std::time::Duration,
    /// A paste the thread has not answered yet; its answer, when it comes, is stale and dropped.
    pending: bool,
}

enum Request {
    Get,
    Set(String),
}

impl TimedClipboard {
    pub fn new(clipboard: Box<dyn Clipboard + Send>, deadline: std::time::Duration) -> Self {
        let (requests, incoming) = std::sync::mpsc::channel::<Request>();
        let (answer, answers) = std::sync::mpsc::channel();
        let (done, finished) = std::sync::mpsc::channel();
        let spawned = std::thread::Builder::new()
            .name("raphp-clipboard".to_owned())
            .spawn(move || {
                let mut clipboard = clipboard;
                while let Ok(request) = incoming.recv() {
                    match request {
                        Request::Get => {
                            if answer.send(clipboard.get()).is_err() {
                                break;
                            }
                        }
                        Request::Set(text) => clipboard.set(&text),
                    }
                }
                drop(clipboard); // before saying so: the caller may close the connection the clipboard uses
                let _ = done.send(());
            });

        Self {
            requests: spawned.is_ok().then_some(requests),
            answers,
            finished,
            deadline,
            pending: false,
        }
    }
}

impl Clipboard for TimedClipboard {
    fn get(&mut self) -> Option<String> {
        if self.pending {
            match self.answers.try_recv() {
                Ok(_stale) => self.pending = false,
                Err(_) => return None, // still waiting for the owner, or the thread is gone
            }
        }
        self.requests.as_ref()?.send(Request::Get).ok()?;
        match self.answers.recv_timeout(self.deadline) {
            Ok(text) => text,
            Err(std::sync::mpsc::RecvTimeoutError::Timeout) => {
                self.pending = true;
                None
            }
            Err(std::sync::mpsc::RecvTimeoutError::Disconnected) => None,
        }
    }

    fn set(&mut self, text: &str) {
        if let Some(requests) = &self.requests {
            let _ = requests.send(Request::Set(text.to_owned()));
        }
    }
}

impl Drop for TimedClipboard {
    /// Ends the thread and waits a little for it to let the clipboard go. A thread stuck in a paste that never
    /// ends is left behind rather than freezing the UI's exit.
    fn drop(&mut self) {
        if self.requests.take().is_some() {
            let _ = self
                .finished
                .recv_timeout(std::time::Duration::from_secs(1));
        }
    }
}
