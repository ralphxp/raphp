//! Time for the UI loop. The window backend uses the real clock; the headless backend uses a manual one that
//! only moves when a test says so, so that what depends on time (frame pacing now, animations later) can be
//! tested exactly, without sleeping (plan P3.4).

use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

pub(crate) trait Clock: Send + Sync {
    /// Time since the shim started.
    fn now(&self) -> Duration;

    /// How long the loop may sleep waiting for `remaining` to pass. `None` means time does not pass by
    /// itself (a manual clock): the loop waits for a message instead, and an advance of the clock is one.
    fn sleep_budget(&self, remaining: Duration) -> Option<Duration>;
}

/// The real, monotonic clock.
pub(crate) struct SystemClock {
    start: Instant,
}

impl SystemClock {
    pub fn new() -> Self {
        Self {
            start: Instant::now(),
        }
    }
}

impl Clock for SystemClock {
    fn now(&self) -> Duration {
        self.start.elapsed()
    }

    fn sleep_budget(&self, remaining: Duration) -> Option<Duration> {
        Some(remaining)
    }
}

/// A clock that starts at zero and moves only when [`Self::advance`] is called.
#[derive(Default)]
pub(crate) struct ManualClock {
    millis: AtomicU64,
}

impl ManualClock {
    pub fn advance(&self, millis: u64) {
        // Saturating: a test that advances by u64::MAX must not wrap the clock back to the past.
        // A compare-exchange loop rather than `fetch_update` (deprecated in Rust 1.100) or its successor `try_update`
        // (not in every toolchain from the MSRV, 1.95, on).
        let mut now = self.millis.load(Ordering::SeqCst);
        while let Err(actual) = self.millis.compare_exchange_weak(
            now,
            now.saturating_add(millis),
            Ordering::SeqCst,
            Ordering::SeqCst,
        ) {
            now = actual;
        }
    }
}

impl Clock for ManualClock {
    fn now(&self) -> Duration {
        Duration::from_millis(self.millis.load(Ordering::SeqCst))
    }

    fn sleep_budget(&self, _remaining: Duration) -> Option<Duration> {
        None
    }
}
