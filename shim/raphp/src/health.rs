use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Mutex, OnceLock};

type PoisonHook = Box<dyn Fn(&str) + Send + Sync>;

/// Whether the shim still works, and the last reason it did not. Shared between the threads that call
/// into the shim and the UI thread.
#[derive(Default)]
pub(crate) struct Health {
    /// Set by the first failure, before its last event is queued: only one caller tells the hook.
    claimed: AtomicBool,
    /// Set once that event is queued: whoever sees the shim poisoned can read why (P10.13, F130).
    poisoned: AtomicBool,
    error: Mutex<String>,
    on_poison: OnceLock<PoisonHook>,
}

impl Health {
    pub fn is_poisoned(&self) -> bool {
        self.poisoned.load(Ordering::SeqCst)
    }

    /// Records a failure that leaves the shim usable (a bad argument).
    pub fn set_error(&self, message: impl Into<String>) {
        *self.lock() = message.into();
    }

    /// Marks the shim as failed for good. The first cause is kept: later failures are consequences.
    ///
    /// The shim reads as poisoned only once the hook has queued the last event, so a reader that sees it
    /// poisoned always finds that event; a later failure returns only once that is so too.
    pub fn poison(&self, message: impl Into<String>) {
        let first = {
            let mut error = self.lock();
            if self.claimed.swap(true, Ordering::SeqCst) {
                None
            } else {
                *error = message.into();

                Some(error.clone())
            }
        };

        let Some(cause) = first else {
            while !self.poisoned.load(Ordering::SeqCst) {
                std::thread::yield_now();
            }

            return;
        };
        // Set when this returns or the hook panics: a later failure must never wait for it in vain.
        struct Visible<'a>(&'a AtomicBool);
        impl Drop for Visible<'_> {
            fn drop(&mut self) {
                self.0.store(true, Ordering::SeqCst);
            }
        }
        let _visible = Visible(&self.poisoned);
        // Told once, outside the lock, and only about the first cause.
        if let Some(hook) = self.on_poison.get() {
            hook(&cause);
        }
    }

    /// Registers what to do when the shim is poisoned (queue a last event for PHP). Once only.
    pub fn on_poison(&self, hook: impl Fn(&str) + Send + Sync + 'static) {
        let _ = self.on_poison.set(Box::new(hook));
    }

    pub fn error(&self) -> String {
        self.lock().clone()
    }

    fn lock(&self) -> std::sync::MutexGuard<'_, String> {
        // A panic while holding this lock must not make the error unreadable: that is when it matters.
        self.error
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
    }
}

#[cfg(test)]
mod ordering_tests {
    use super::Health;
    use std::sync::{Arc, Mutex};

    #[test]
    fn the_shim_reads_as_poisoned_only_once_the_last_event_is_queued() {
        let health = Arc::new(Health::default());
        let seen_during_hook = Arc::new(Mutex::new(None));
        let (weak, seen) = (Arc::downgrade(&health), Arc::clone(&seen_during_hook));
        // The hook stands for queueing `shim.failed`: while it runs, nobody may see the shim poisoned yet.
        health.on_poison(move |_| {
            let poisoned = weak.upgrade().map(|health| health.is_poisoned());
            *seen.lock().unwrap() = poisoned;
        });

        health.poison("first");
        health.poison("second"); // a later failure returns at once: the first is already visible

        assert_eq!(*seen_during_hook.lock().unwrap(), Some(false));
        assert!(health.is_poisoned());
        assert_eq!(health.error(), "first");
    }

    #[test]
    fn a_hook_that_panics_still_leaves_the_shim_poisoned() {
        let health = Arc::new(Health::default());
        health.on_poison(|_| panic!("the hook failed on purpose"));
        let poisoning = Arc::clone(&health);
        assert!(
            std::thread::spawn(move || poisoning.poison("first"))
                .join()
                .is_err()
        );

        assert!(health.is_poisoned());
        health.poison("second"); // and a later failure does not wait for it forever
    }
}
