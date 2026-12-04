# Raphp

> **Raphp** (Ralph PHP, pronounced "raf-pee") is the name of the project, formerly code-named niphy. Nothing is published yet.

An async PHP runtime with an optional native GUI.

- **Runtime:** a long-running, event-driven runtime for PHP built on Revolt and Amp, with workers, IPC and a standard library.
- **GUI (optional):** a native desktop UI driven from PHP through FFI and a small Rust library, with no browser engine.
- **Standalone apps:** an application ships as a single binary that needs no PHP installed.

## Status

**Early development, not released.** The runtime, workers and IPC, the HTTP and WebSocket stack, the native UI and packaging into a single binary are built and tested; so is a web application layer (sessions, forms, CSRF, authentication, tracing). The first release, 0.1, is being prepared ([`docs/RELEASING.md`](docs/RELEASING.md)). To start, read [`docs/guide/installation.md`](docs/guide/installation.md). What has been done is in [`docs/PROGRESS.md`](docs/PROGRESS.md).

## Documents

| File | What it is |
|---|---|
| [`docs/FRAMEWORK.md`](docs/FRAMEWORK.md) | The design: architecture, protocols, decisions, risks |
| [`docs/IMPLEMENTATION_PLAN.md`](docs/IMPLEMENTATION_PLAN.md) | The step-by-step plan and acceptance checks |
| [`docs/SPIKE_REPORT.md`](docs/SPIKE_REPORT.md) | The Phase 0 evidence |
| [`docs/PROGRESS.md`](docs/PROGRESS.md) | What has actually been done so far |
| [`docs/BLOCKING_CALLS.md`](docs/BLOCKING_CALLS.md) | Which PHP calls stop the event loop, and what to use instead |
| [`docs/BENCHMARKS.md`](docs/BENCHMARKS.md) | Soak and performance measurements |
| [`docs/guide/`](docs/guide/README.md) | The guides: setup, the runtime, workers, the UI, packaging (also as a website: `php examples/docs-site/main.php`) |
| [`docs/api/`](docs/api/README.md) | The API reference, generated from the code (`make api`) |

## Requirements

- Linux (the first supported platform)
- PHP 8.5 with the `ffi`, `json`, `mbstring`, `openssl`, `pcntl`, `posix`, `sockets`, `sodium` and `zlib` extensions
- Composer
- Rust (for the native window library only); the full list is in [`docs/guide/installation.md`](docs/guide/installation.md)

## Contributing

Read [`CONTRIBUTING.md`](CONTRIBUTING.md). Everyone taking part follows the [code of conduct](CODE_OF_CONDUCT.md).
Report a security flaw privately, as [`SECURITY.md`](SECURITY.md) says, not in a public issue.

## License

[MIT](LICENSE), Copyright (c) 2026 Codizium.
