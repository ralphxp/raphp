# Windows and macOS (design note, plan P8.7)

What Raphp would need to run on Windows and macOS. Today it runs on Linux x86_64 only (FRAMEWORK 11). Nothing here is built or measured on those systems. The note lists every Linux-only mechanism Raphp uses, what could take its place, and the one hard problem: the main thread on macOS.

Status: **Proposed** (FRAMEWORK D92).

## Headless first

The headless runtime (HTTP server, workers, IPC) is the easier half, and it does not wait for the UI. Amp and Revolt run on all three systems. The Linux-only parts are in the process and IPC layer:

| Mechanism (Linux) | Where | Windows | macOS |
|---|---|---|---|
| The worker channel: a Unix socket pair with `SOCK_CLOEXEC`, given to the worker as descriptor 3 | `ChannelFactory`, `ProcessSpawner` | PHP's `socket_create_pair()` offers only `AF_INET` there, and a child cannot be handed a numbered descriptor. **A loopback TCP connection** the worker opens to the master, with a one-time token on its command line, or a named pipe through FFI | A socket pair works. `SOCK_CLOEXEC` does not exist: set `FD_CLOEXEC` with `fcntl` right after creating the pair. Descriptor 3 works as on Linux |
| Closing every other descriptor in the child (`close_range`) | `DescriptorGuard` | Handles are not inherited unless asked for: start the worker with an explicit handle list (`PROC_THREAD_ATTRIBUTE_HANDLE_LIST`), through FFI | No `close_range`: mark descriptors close-on-exec, or close them in a loop up to the descriptor limit |
| The worker dies with its master (`prctl(PR_SET_PDEATHSIG)`) | `ParentDeathSignal` | A **job object** with "kill on job close": the workers die when the master's handle closes, even if the master crashes | No equivalent call. The worker watches its parent with `kqueue` (`EVFILT_PROC`, `NOTE_EXIT`) and ends itself |
| Signals (`SIGTERM`, `SIGKILL`) and `pcntl` | Supervisor, worker runtime | No pcntl. Ask a worker to end with `bye` on the channel, then `TerminateProcess` after the grace time | As on Linux |
| Memory files (`memfd_create`, sealing), read through `/proc/PID/fd` | `MemoryFile`, `Blob`, the shim loaded from memory | Blobs: a file in the master's own folder in the temporary folder, deleted when let go (D98, built in P10.13). The shim from memory: not yet | Blobs: the same file (D98); there is no sealing. The shim from memory: not yet |
| Process memory from `/proc/PID/status` | `ProcessMemory` (memory limits) | `GetProcessMemoryInfo` through FFI | `proc_pidinfo` through FFI, or `ps` |
| The program's own path (`/proc/self/exe`) | `SelfCommand` | `GetModuleFileName`, or `PHP_BINARY` | `_NSGetExecutablePath`, or `PHP_BINARY` |
| Landlock sandboxing | `docs/PERMISSIONS.md` (proposed) | None. AppContainer is the nearest thing | The sandbox profile API is deprecated. None |

Each row is a small interface already, or easy to make one, with one implementation per system. The tests that start real workers would run on each system in CI.

**The single executable.** static-php-cli builds `micro.sfx` for Windows and macOS too. The packing step (`build/raphp-build.sh`) is bash and assumes Linux tools; it would need a Windows equivalent, or be cross-built from Linux, which is untested.

**Distribution.** Unsigned programs are blocked or warned about by default:

- On macOS a binary needs a Developer ID signature and Apple's notarization.
- On Windows an Authenticode signature avoids SmartScreen warnings.

Both need paid certificates and a step in the release process (`docs/RELEASING.md`).

## The window: what carries over

The shim's main pieces already run on all three systems:

- **Portable already:** winit (windows and input), softbuffer (putting pixels on a window), tiny-skia (drawing), cosmic-text (text), taffy (layout).
- **Linux-only, to replace:**

| Linux part | Windows | macOS |
|---|---|---|
| Clipboard: smithay-clipboard (Wayland) | arboard, or the Win32 clipboard | arboard, or `NSPasteboard` |
| File dialogs: the desktop portal over D-Bus (zbus) | `IFileOpenDialog` (COM) | `NSOpenPanel` and `NSSavePanel` |
| A dialog's parent window: xdg-foreign (Wayland) | The window handle (HWND) | The parent `NSWindow` |
| Light or dark mode: the portal's appearance setting | The registry value and its change message | `NSApp.effectiveAppearance` and its notification |
| Tray: StatusNotifierItem over D-Bus | `Shell_NotifyIcon` | `NSStatusItem` |
| Loading the shim from memory | Not possible: write it to a private temporary file, check its checksum, load it | Not possible: the same as Windows |

rfd was refused on Linux (F64), but on Windows and macOS it calls these native dialogs directly. It could be the dialog layer there, after the same review.

The protocol, the C ABI and the PHP side do not change. Each system gets its own module behind the same shim functions.

## macOS: the main thread

**This is the one real design problem.** On macOS the user interface must run on the process's main thread: AppKit requires it, and winit enforces it. In Raphp, PHP owns the main thread and the shim starts its own UI thread (section 7.2), so this design cannot work on macOS as it is.

Three ways out:

| Option | How | For | Against |
|---|---|---|---|
| **1. A UI process** | The shim runs as its own small executable. The PHP master starts it like a worker and sends the same batches of commands over a socket instead of through FFI; events come back the same way | The protocol already passes JSON batches, so only the transport changes. A crash in native UI code no longer takes PHP down. The same design could serve all three systems | One more process and executable to sign. A canvas's pixels and large text cross a socket (a shared memory file would carry them). Each batch takes longer: a small call between master and worker over the socket takes 0.163 ms at the median here (`docs/BENCHMARKS.md`, A), against a frame budget of about 16 ms |
| 2. A native host that embeds PHP | A Rust or C program owns the main thread, runs the UI there, and runs PHP (the embed SAPI) on a second thread | One process; FFI as today | PHP is then not the program but a library inside one: the static PHP build, `micro.sfx` and the packing all change. The embed SAPI on a non-main thread needs care |
| 3. PHP on a second thread | Hand the main thread to the shim from inside PHP | — | Not possible: the CLI SAPI runs the script on the main thread, and it cannot be moved |

**Recommendation: option 1.** It reuses the command and event protocols as they are, and it keeps PHP a normal program. It is also a fallback on Linux and Windows for anyone who wants native crashes contained. The first step is a measurement on Linux: the same UI soak (P7.0) through a socket instead of FFI, to see the frame cost before deciding.

## Order, if these are pulled in

1. **Headless on macOS:** the socket pair flag, parent death through `kqueue`, `shm_open`, the process-memory call. It is close to Linux and small.
2. **Headless on Windows:** the loopback channel, job objects, the end of a worker without signals, file mappings. Larger: no fork, no signals, no descriptors.
3. **A UI process,** built and measured on Linux.
4. **The window on Windows:** the shim's per-system modules (clipboard, dialogs, appearance, tray). With option 1 it can also stay in-process there.
5. **The window on macOS,** through the UI process.

Each step needs a machine or a CI runner of that system. Nothing here has been run on Windows or macOS yet.
