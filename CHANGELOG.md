# Changelog

All notable changes are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/); `docs/RELEASING.md` gives the rules for 0.x.

## [Unreleased]

### Added

- `Raphp\Async` (plan P10.2): Raphp's own futures (`Future`, `DeferredFuture`, `async()`, `delay()`, `await()`, `awaitAll()`, `awaitFirst()`, `awaitAny()`, `awaitAnyN()`) and cancellations (`Cancellation`, `CancelledException`, `TimeoutCancellation`, `DeferredCancellation`, `CompositeCancellation`, `NullCancellation`, `SignalCancellation`), in place of Amp's core, with the same names and methods.
- The HTTP benchmark (plan P10.1): `tools/bench/http-compare.php` measures a bare socket server, Amp's server, Raphp's server and nginx + PHP-FPM under the same load (oha): requests per second over several runs (median and spread), latency, CPU per request, memory and memory per idle connection. `tools/bench/http-target.php` is the server it measures, in three layers. Written to run on Linux, macOS and Windows; measured on Linux so far.
- Design notes (plan P8.7): `docs/ACCESSIBILITY.md` (screen readers through AccessKit) and `docs/PLATFORMS.md` (what Windows and macOS would need).

### Changed

- **Breaking:** Raphp's methods now take `Raphp\Async\Cancellation`, and return and await `Raphp\Async\Future`, instead of Amp's (plan P10.2). To update, change the imports: `Amp\X` becomes `Raphp\Async\X`, and `Amp\Future\await()` becomes `Raphp\Async\await()` (the guide's event-loop page has the table). Raphp's cancellations and exceptions are still Amp's too while Raphp uses Amp packages, so they work with Amp's own functions; an RPC method declaring an `Amp\Cancellation` parameter keeps working.

### Fixed

- The mutation-testing tool counted a mutant as killed when PHPUnit refused its arguments and ran no test (an empty `--filter`). It now reports such a run as invalid, and an empty filter means the default one. Earlier mutation results that used an empty filter were run again (F111).

## [0.1.0] - 2026-12-03

### Security

The security review of plan P8.4 (`docs/SECURITY_REVIEW.md`):

- A worker could make the master hold hundreds of MiB with large requests it kept waiting: requests being handled are now bounded by the memory their decoding took (`RpcPeerOptions::inboundBytes`, 32 MiB), and let their parameters go when the handler returns.
- A worker could push the master past its in-flight limit with an answer to a request not sent yet, and flood its log with answers to requests never sent: both now end the connection as protocol violations.
- Any program on the session bus could answer a file dialog (and choose the file) or change the light/dark setting: only the portal's answers are taken, and request tokens are random.
- Memory files (the shim inside a package, blobs) could be changed after they were checked: they are sealed, and only sealed ones are taken from another process.
- Cloning a `Shim`, `MemoryFile` or `Blob` freed native memory twice: they cannot be cloned.
- A package without its shim loaded any `libraphp.so` next to it; a bundle never checked its shim: a missing shim now stops the build unless `RAPHP_EMBED_SHIM=none`, a bundle carries the shim's checksum, and a shim others can change is refused.
- A very large window could abort the process when its frame could not be allocated: frames over 512 MiB are not drawn.
- A paste could freeze the UI when the clipboard's owner never answered: it now waits at most half a second.

### Fixed

- The router decoded the whole path before matching, so `%2F` moved segment boundaries and a parameter could never contain `/`. It now splits the path first and decodes each segment.
- A worker definition's handshake timeout was cut to 5 seconds by the connection's own timer.
- `Library::start()` let a `JsonException` out where it promises `ShimException`; a `shim.failed` reason could make an event larger than the documented maximum; the build accepted `.` and `..` as names; the container test relabelled the folder it was given.
- The shim's builds use `--locked`.
- The shim passes clippy from Rust 1.100: `as_chunks` in place of `chunks_exact(4)`, and no deprecated `fetch_update` (F85).
- Starting a worker would have failed on a glibc older than 2.34: `DescriptorGuard` declared `close_range` for FFI; it now uses the system call.
- `docs/protocol/text-input.md` said a text input's revision restarts when PHP sets the text; it only ever goes up.
- A filesystem test counted loop ticks against a fixed number, which a fast disk could not reach; it now scales with how long the read took.
- Four tests still expected the shim's diagnostics without the frame-timing fields added for Checkpoint 3.
- `make shim`, `make glibc` and `make window-test` run their scripts through `bash`: the scripts are committed without the execute bit, so running them directly failed on a fresh checkout.
- The heartbeat no longer counts the time before a peer's `hello` as silence, so a worker that is slow to start on a loaded machine is no longer declared crashed.

### Changed
- New dependency: `amphp/http-server-session` ^3.0 (sessions).
- The API reference leaves out methods marked `@internal` on a one-line docblock too.
- `league/commonmark` is a dependency (for the docs site); the other examples exclude it from their packages.
- Checks while working: `make changed` (`tools/test-changed.py`) runs only the tests and checks for what changed since the last commit; the whole suite (`make check`) is for a phase checkpoint or on request. The mutation tool for the shim runs only the test modules that belong to the changed file.
- Renamed the project from the code name niphy to Raphp (namespace `Raphp\`, `libraphp`, `raphp.json`, `RAPHP_*` variables, CLI `rlm`). Spike code under `spikes/` keeps the old names.

### Added

- The release process (plan P8.6): `docs/RELEASING.md` (versioning rules, what a release contains, how to check a download, the steps) and `tools/release/release.php`, which checks a release (semantic version, changelog section, clean tree, no existing tag) and writes the source archive, the shim and optional single executables with `SHA256SUMS` and an SSH signature. It never tags or publishes. `.gitattributes` keeps editor and assistant settings out of the source archive.
- An example web site (plan P9.8), `examples/web-app`: sign-up, login, a validated form with CSRF protection, a message in the session, signed share links, API tokens and request ids, with a `--self-check`; it builds into one binary. The guides gain a Security section (Authentication, CSRF Protection); Tracing moves to Architecture Concepts.
- Tracing (plan P9.7): `Raphp\Http\RequestTracing` gives every request a trace id (in the `X-Request-Id` response header, and continued from trusted `traceparent` or `X-Request-Id` headers when asked); every log line written in a trace carries `trace` and `span` (`TraceProcessor`, added by `LoggerFactory`); calls to workers carry the trace, so a worker's log lines join the request's; `Raphp\Tracing\Tracer::span()` times parts of the work in the log; `Trace::wrap()` carries the context into `async()`. The IPC envelope's `trace` field now holds `<trace id>.<span id>`. Guide: `docs/guide/tracing.md`.
- Authentication (plan P9.6): `Raphp\Auth\Authenticator` logs users in with a password (`attempt()`), keeps them logged in through the session, and guards routes (`protect()`, `guard()`: a redirect to the login page or 401). Passwords are Argon2id hashes made in a worker (`SodiumPasswordHasher` there, `WorkerPasswordHasher` in the server); an unknown user takes the same path as a wrong password; logging in renews the session id and the CSRF token; `LoginThrottle` counts failures per account and per address; `ApiTokens` and bearer tokens for programs. The application provides its users (`UserProvider`, `Authenticatable`). `CsrfProtection::KEY` is public. Guide: `docs/guide/authentication.md`.
- Named routes and URL generation (plan P9.5): `HttpServer::route(..., name:)`, `HttpServer::urls()` with `path()`, `absolute()` and `signed()`; `UrlSigner` signs URLs with an expiry and guards routes with `protect()`. Guide: `docs/guide/url-generation.md`.
- CSRF protection (plan P9.4): the `CsrfProtection` middleware refuses unsafe requests (403) whose `Origin`/`Referer` is another site or that lack the session's token (`_csrf` field or `X-CSRF-Token` header); `CsrfProtection::field()` and `token()` give out masked tokens. `FormReader::read()` returns the same form when called again for a request. Guide: `docs/guide/csrf.md`.
- Forms and validation (plan P9.3): `FormReader` reads urlencoded and multipart forms, writing uploads to disk as they arrive and refusing anything over its limits at once (413), malformed bodies (400) and other bodies (415); `Form` and `UploadedFile`. `Raphp\Validation`: `Field`, `Validator` and `ValidationResult`, which convert form strings to their types, report every error at once, and answer 422. Guides: `docs/guide/validation.md`, and forms and uploads in `docs/guide/requests.md`.
- Sessions (plan P9.2): the `Sessions` middleware and `Session::of($request)`. Requests of one browser take turns with its session, so no write is lost; sessions end after 30 minutes unused or 8 hours in all; unknown or made-up ids are never taken up; `regenerate()` for logging in, `clear()` for logging out; an 8 KiB size limit. Kept in the master's memory by default (`MemorySessionStorage`, at most 10,000), or in any Amp `SessionStorage`. Guide: `docs/guide/sessions.md`.
- Cookies (plan P9.1): `Raphp\Http\Cookies` reads and sets plain, signed and sealed cookies with safe defaults (`HttpOnly`, `SameSite=Lax`, `Path=/`, `Secure` over TLS). Signed and sealed values are bound to the cookie's name and carry an expiry the server checks; a list of keys allows rotation. Guide: `docs/guide/cookies.md`.
- Documentation (plan P8.5): developer guides in `docs/guide/`, one topic per page, arranged like a framework manual (Getting Started, Architecture Concepts, The Basics, Workers, Desktop UI, Utilities, Testing), with every sample run; their order in `docs/site.json`.
- An API reference generated from the code (`make api`, `tools/apiref/generate.php`, in `docs/api/`); `make check` fails when it is out of date.
- `examples/docs-site`: the documentation as a website, served by Raphp (a worker renders the Markdown), exportable as static files (`--export`), with a `--self-check` and search; it packs into one binary that carries the docs.
- `build.json` `include`: repository files an application reads at run time, packed at the same path (plain relative paths only, never the package's own parts or symbolic links).
- Large payloads (plan P8.3): `Raphp\Rpc\Blob` sends a payload of any size from the master to a worker as a memory file, with only a checked reference in the call; handlers take a `Blob` parameter. `MemoryFile` gains `createEmpty()`, `size()`, `descriptor()` and `openOf()`.
- `RpcPeerOptions::outboundBytes` (16 MiB by default): the RPC outbound queue is bounded by bytes as well as by count, and a sender held back encodes nothing until there is room (F48).
- TLS (plan P8.1): `Raphp\Network\Tls` builds Amp's server and client contexts with checks at start; `HttpServer::expose()`, `Network::listen()`/`connect()`, `HttpClient` and `WebSocketConnector` take one. Clients find the system's trusted CAs where the distribution keeps them. `SelfSignedCertificate` makes a local certificate without the `openssl` command.
- `Network::resolve()`, and a DNS resolver that never falls back to blocking lookups when `/etc/resolv.conf` is missing.
- `CompressingStream` and `DecompressingStream` (gzip, zlib, raw); decompressing has a required output limit and refuses truncated or trailing data.
- `Raphp\Crypto\Crypto` (random tokens, BLAKE2b, MACs, sealing with XChaCha20-Poly1305, derived keys), `Raphp\Filesystem\Path` (with `within()` for untrusted paths) and `Raphp\Http\Url`.
- `examples/http-server`: `--tls`, `--tls-cert` and `--tls-key`.
- Example `examples/http-server` (step P7.5): a JSON API, static files and a WebSocket feed with the work in worker processes, and a `--self-check`.
- The PHP build adds the `ctype` and `filter` extensions (F84), and restores lost execute bits on the sources' scripts and the previous output when its work directory was copied.
- The build command checks that the PHP it packs has every extension the packed packages require, and stops naming the missing ones (F84).
- WebSocket (step P7.4): `Raphp\WebSocket` with an endpoint mounted on the HTTP server (`HttpServer::websocket()`), a connector, limits for both sides (size, heartbeat, rate), origin checking against cross-site use, and a `Broadcaster` that drops a client that cannot keep up instead of holding its messages.
- HTTP client (step P7.3): `Raphp\Http\HttpClient` with limits on every request (`ClientLimits`), kept-alive connections per host, one exception naming the request, resending only requests that never reached the server; works around two Amp defects (endless reconnects, a body kept after a redirect).
- HTTP server (step P7.2): `Raphp\Http\HttpServer` with routes, Amp middleware, an error boundary answering 500, request limits (`ServerLimits`) and an orderly stop under the kernel; `TCP_NODELAY` on TCP listeners. Soaked at 50,000 requests within the memory budget.
- Network services (step P7.1): `Raphp\Network\Network` connects and listens over TCP and Unix sockets and binds UDP, with addresses checked first and one exception that names the address.
- The network packages of tier 2 (step P7.0): amphp/socket, http-server, http-client, websocket-server and websocket-client. An application's `build.json` can exclude packages it does not use (`"exclude"`).
- The support matrix (step P6.8): standalone binaries need glibc 2.17 or newer on x86_64 Linux; tested on CentOS 7, Debian 12 and Fedora 44.
- The clean-container test (step P6.7): `build/container-test.sh` runs a standalone binary in images with no PHP and no network; hello-gui passes on Debian 12 (glibc 2.36) and CentOS 7 (glibc 2.17). `hello-gui --scan-once` scans without a user.
- The build command (step P6.6): `build/raphp-build.sh --app=DIR --layout=single|bundle|phar` builds an application described by its `build.json` into one executable, a folder with the shim beside the executable, or a phar.
- The shim inside the binary (step P6.5): the phar carries the shim, which `ShimLocator` checks by sha256 and loads from a memory file; a packed application is one file.
- `WorkerArguments::isWorker()` (step P6.4): what an application's single entry point checks to run as a worker or as the master; in the standalone binary a master killed outright leaves no worker behind.
- The standalone binary (step P6.3): `build/binary/build.sh` combines `micro.sfx` with an application's phar and bakes `build/binary/raphp.ini` in; `hello-gui` runs as one file with no PHP installed.
- The phar packer (step P6.2): `build/phar/build.sh` packs `examples/hello-gui` with Box into `dist/hello-gui.phar` without development packages; the example's entry is now also its worker (`--role=worker`).
- Portable builds (step P6.1): `build/php/build.sh`, the pinned recipe for PHP and `micro.sfx` (glibc 2.17), and `make shim-portable`, the shim built with cargo-zigbuild for glibc 2.17 (the native build needs 2.43).
- A draft guide to building a user interface (`docs/guide/ui.md`, step P4.9), written against `examples/hello-gui`.
- `examples/hello-gui` (step P4.8): a file scanner in a real window with the scan in a worker process, cancel, and a button that crashes the worker to show the recovery; `tools/bench/ui-soak.php`, the master's memory under a UI workload.
- Theming (step P4.7): the shim draws with a theme set by `app.theme` (colors and a font family) and reports the desktop's light or dark setting (`appearance.changed`, from the Settings portal); in PHP, `Theme` with light and dark presets and spacing tokens, and an `Application` that follows the desktop by default.
- State and worker integration (step P4.6): `WorkerClient` calls a supervised worker from a handler with progress callbacks; a text input's `onChange` runs after a short pause in typing, on Enter, or when the input loses the focus; and a re-render never overwrites what the user typed after the last commit (`base_rev`).
- The application kernel (step P4.5): `Application` opens windows with screens, renders each window once per loop turn after its state changes, closes windows on request and quits when the last one closes, stops with an error when the UI fails (or carries on without it, if asked), and shuts down in order: the windows close first, then the workers drain. `Window` describes how a window opens.
- Event dispatch (step P4.4): `UiEventDispatcher` runs each widget handler (`onClick`, `onToggle`, `onChange`, `onSubmit`, typed exactly) in a Fiber of its own, concurrently, through PSR-15-shaped UI middleware, inside an error boundary that logs a failure and keeps the UI running; every shim event is also published to PSR-14 listeners.
- The command batcher (step P4.3): `CommandBatcher` sends the shim commands queued in one loop turn as one batch at its end, never splits a render, keeps to the shim's limits, and leads every `error` event back to the command and origin that caused it.
- The virtual tree (step P4.2): `VirtualTree` turns each render of a screen into the smallest set of shim commands (changed properties only, one destroy per removed subtree, the fewest moves on a reorder), keeps widget ids stable by key or position, and ignores late events about removed widgets.
- PHP widgets and screen state (step P4.1): `Column`, `Row`, `Label`, `Button`, `Checkbox`, `TextInput`, `ProgressBar`, `ScrollView` and `Canvas` as immutable value objects with roles, keys and accessible labels, checked against the shim's limits when made; `Screen` and `ScreenState`, which changes an application's own readonly state class through its constructor.
- A tray icon for the shim (step P3.12c): `tray.show`, `tray.set`, `tray.hide` and `tray.simulate` for an icon with a menu (items, check items, separators), served as a StatusNotifierItem with a D-Bus menu by our own code on zbus; a missing tray host is never an error but a `tray.status` event (`shown` or `unavailable`), and the icon follows a host that starts or stops later; `tray.activated` and `tray.menu` events; tests against a fake tray host on a private bus and an opt-in test on the real session; a tray icon in the window-check example, and checklist rows Y1 to Y6.
- File dialogs for the shim (step P3.12b): `dialog.open` for open, save and folder dialogs from the desktop's file chooser portal, over their window on Wayland and X11, answered by exactly one `dialog.result` event (chosen, cancelled or failed); `dialog.close` and `dialog.simulate`; a client of the portal of our own on zbus that never starts another program and never reports a failure as a cancel; tests against a fake portal on a private bus and an opt-in test with a real portal; Open, Folder and Save as in the window-check example, and checklist rows D1 to D7.
- Canvas for the shim (step P3.13): a `canvas` widget that draws a list of rectangles, lines, paths, circles and text sent in its `ops` property, checked as a whole when set; golden pictures of a chart at two scales.
- Menus for the shim (step P3.12a): `menu_item` and `menu_separator` widgets, an `anchor` on `overlay.show` that opens a menu under a widget (above it when there is no room below), a menu that closes itself when an item is chosen (`overlay.dismissed` with `activated`), and arrow-key navigation; golden picture and tests, window-check example and checklist rows.
- Text input for the shim (step P3.11): a text field the user can edit with caret, selection, word jumps, mouse and keyboard, clipboard (the system one on Wayland), input-method composition, scrolling of long text, and events that tell PHP what was typed with a revision so that a later re-render cannot overwrite it.
- Core widget looks, shim-side animation and an overlay layer for the shim (step P3.10): buttons, checkboxes and text inputs react to the pointer and keyboard with a fade, a pressed look and a focus ring; a progress bar can sweep by itself with the shim asking for each frame; and a layer for menus (`overlay.show`, `overlay.hide`) that is drawn above everything, hit first, kept inside the window and dismissed by an outside click or Escape.
- Input and focus for the shim (step P3.9): pointer, keyboard and wheel events with hit testing, keyboard focus (click, Tab, Enter and Space), shim-side scrolling, and two commands, `widget.focus` and `input.simulate`, the latter driving a window as if the user had, which is how the interaction is tested without a screen.
- Text and drawing for the shim (step P3.8): widgets are painted on the CPU with real fonts in both the headless and the window backend, a scroll view clips and scrolls, and golden-picture tests with a written tolerance check the look.
- Layout for the shim (step P3.7): widgets are placed by a flexbox subset (Taffy) in logical pixels, with a new `grow` property, exact rectangles tested for a table of cases, and HiDPI rounding that keeps touching widgets touching.
- Window backend for the shim (step P3.6): real windows on Wayland and X11 through winit, drawn only when the window system asks, with events for close requests, focus, resizing and scale; opt-in tests that open a real window, and a checklist for the part only a person can check.
- PHP binding for the shim (step P3.5): a loader that checks FFI, the files and the ABI version and says what to do when something is wrong; a `Shim` that sends batches, watches the shim's wake-up descriptor in the event loop and delivers its events in order; and a rule that a started worker inherits only the descriptors it is given.
- Shim headless backend (step P3.4): the shim's loop, commands and events run with no window system, on a clock that moves only when told to, with in-memory pictures of the windows, frame pacing and a memory budget, so that the whole path from PHP can be tested without a display.
- Shim command model (step P3.3): a strict command protocol for windows and widgets with a tree that the shim owns, errors reported as events tied to their batch, a read-only diagnostic call, golden test files and a written ordering contract.
- Shim event queue (step P3.2): events from the shim to PHP through a queue and a wake-up descriptor, with coalescing of continuous events, back-pressure, a contract for oversized events, and a last `shim.failed` event when the shim fails.
- Shim workspace and C ABI (step P3.1): `libraphp` with five functions, a committed C header, a contract for panics and for failure of the shim's UI thread, and a glibc report; a Rust mutation-testing tool.
- Blocking-calls guide (step P2B.5) and the `examples/large-file` demonstration: which PHP calls stop the event loop, how long they stalled it, and what to use instead.
- Optional accelerators (step P2B.4): a detector for ext-uv, ext-ev, ext-event and ext-eio and the running event-loop driver; the test suite was run under ext-uv and ext-ev.
- Stream helpers (step P2B.3): a line splitter with a limit on line length (for chunks and for streams, also as a pipeline) and a stream wrapper that reports how many bytes have been read.
- Process runner (step P2B.2): `ProcessRunner` runs application commands without a shell, captures or streams their output, and stops a command together with everything it started on cancellation, timeout or output limit.
- Filesystem service (step P2B.1): a `Filesystem` interface with a cooperative default that reads, writes, lists and streams files in chunks while the event loop keeps running, and a benchmark of how long the loop stalls.
- Soak and performance baseline (step P2.13): `tools/bench/bench.php` (`make bench`) and `docs/BENCHMARKS.md`, with a soak of 50,000 round trips, a memory tolerance and plateau check, payloads up to the 8 MiB limit, and start-up times.
- Headless example (step P2.12): `examples/headless-worker`, a command-line master calling a worker with progress, Ctrl-C cancellation and recovery from a crashed worker, with tests that run it for real.
- Worker entry (step P2.11): a strict worker command line and a runtime that protects the worker from outliving its master, leaves Ctrl-C to the master, serves calls and ends with a meaningful exit code.
- Supervisor (step P2.10): declared workers and pools, restart with growing waits and a degraded state, killing and restarting a worker that stops answering pings, routing (round-robin, least-busy), recycling by call count or memory, ordered graceful shutdown, and PSR-14 events for every change.
- Process spawner (step P2.9): starts worker processes with a close-on-exec channel, drains and logs their output, collects their exit status without leaving zombies, and makes sure they cannot outlive their master.
- Attribute handlers (step P2.8): `#[RpcMethod]` and `#[Idempotent]`, a method catalog read from the attributes, handlers registered from a container with parameters filled by name and type, and a retry middleware that repeats only idempotent methods.
- Handshake and heartbeat (step P2.7): `hello` exchange with a protocol version check, `bye` with an error code, a graceful `shutdown()`, and a heartbeat that declares a silent peer dead without blaming one that is busy sending a large message.
- RPC peer (step P2.6): `RpcPeer` for calling and answering over a connection, with progress events, cancellation, timeouts, limits that bound memory, a handler registry and middleware (timing, trace id, error mapping).
- IPC transport (step P2.5): a `Transport` interface and `StreamTransport` over a stream socket, with back-pressure, an `end()` that waits for pending writes, and an immediate `close()` that cancels event-loop watchers first.
- IPC messages (step P2.4): a `Kind` enum, an `Envelope` interface, eight immutable message classes and `EnvelopeReader`, which turns decoded lines into typed messages or an `E_PROTOCOL` error.
- IPC codec (step P2.3): `Codec` and `Decoder` interfaces, `JsonLineCodec` (compact ASCII NDJSON, size and depth limits) and a pull-based incremental decoder that recovers from bad lines and stops on an oversize line, plus golden wire-format files in `docs/protocol/golden/`.
- Background task runner (step P2.2): `BackgroundTasks` runs fire-and-forget work, logs failures and supports cancelling all tasks.
- Kernel (step P2.1): starts the application inside the event loop, handles SIGINT and SIGTERM, runs ordered shutdown hooks within a time budget and returns a defined exit code.
- Error model (step P1.6): an `ErrorCode` enum of the nine IPC error codes, an abstract `RaphpException` base, one exception per code, `ApplicationException` for `E_APP_*` codes, and conversion to and from the wire's `error` object.
- Composition root (step P1.5): typed configuration loaded from `raphp.json` plus environment overrides, a PSR-20 UTC clock, a PSR-3 Monolog logger with an enum log level, and a PSR-11 PHP-DI container.
- Design document, implementation plan, Phase 0 spike report and progress tracker under `docs/`.
- Repository scaffold: `LICENSE` (MIT), `README.md`, `CONTRIBUTING.md`, `.editorconfig`, `composer.json` and the directory layout.
