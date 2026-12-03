# The application kernel (PHP), plan P4.5

`Raphp\Ui\Application` wires a started `Shim`, one `VirtualTree` per window, the `CommandBatcher`, the `UiEventDispatcher` and, optionally, the worker `Supervisor` to the `Kernel` (P2.1).

```php
$kernel = new Kernel($logger);
$shim = $library->start(['backend' => 'window']);
$app = new Application($kernel, $shim, $logger, $supervisor);
$app->open(new FilesScreen($client), new Window(title: 'Files', width: 640, height: 480));
exit($app->run());
```

## Lifecycle

| Stage | What happens |
|---|---|
| `open(Screen, Window)` | A window id (one series per application), `window.create`, a `ScreenState` with the screen's initial state, and the first render. Before `run()` they are sent when the loop starts. |
| `run(?main)` | Registers the shutdown hooks (below), then inside the kernel: listens to the shim, starts the supervisor, runs `main` if given, and waits for a stop. Returns the exit code. |
| A state change | Marks the window; at the end of the loop turn every marked window renders **once**, however many changes the turn made. The render's commands go to the batcher as one group (`window N render`). |
| Typing | A text input's `onChange` runs once typing pauses (`textDebounce`, 0.3 s), on Enter, or when the input loses the focus; the next render's new `text` carries `base_rev`, so what the user typed after the commit is never overwritten (`event-dispatch.md`). |
| `build()` throws | Logged at error level; the window keeps what it showed; the next good state renders. |
| `window.close_requested` | The window closes: its tree is destroyed, then the window. When none is left, the application quits with 0 (unless `quitWhenLastWindowCloses: false`). |
| `quit(code)` | The kernel stops with that code (the first request decides; a signal gives 130 or 143). |

## Shutdown order (D47, R14)

The kernel runs shutdown hooks last-registered first. `run()` registers the supervisor's hook (`workers`) **before** the UI's (`ui`), so:

1. **UI first.** What is queued is sent, then the shim is closed (`raphp_shutdown`): the windows disappear at once. Logged as `the UI is closed`.
2. **Workers after.** `Supervisor::stop()`: no new calls, calls in flight finish, `bye`, then the processes end (SIGTERM and SIGKILL only if they do not).

Handlers still waiting (for a worker call, say) do not hold the shutdown up. Tested with a real worker process (`ApplicationShutdownTest`): when the first worker event of the shutdown (`draining`) is published the shim is already closed, the log has `the UI is closed` before it, the worker ends without a kill, and the exit code is 0.

## A UI that fails (D47)

`shim.failed`, or a batch the shim can no longer take at the end of a turn, means the UI is gone for good (a process can start the window backend only once, F61). The application logs it and stops with the kernel's error code (1); the workers get the normal ordered stop. With `continueWithoutUi: true` it logs and carries on with no windows: state changes render nothing and fail nothing, and the workers keep running.

## Not done

- Errors the shim reports about a render (`unknown_widget` and the like) are logged with their command (P4.3, P4.4) and nothing more: a refused render command would mean a bug in the tree, or a limit (more than 64 levels, 100,000 widgets) that re-rendering cannot fix.
- `WorkerClient` (P4.6) is the way handlers call workers: `call(method, params, onProgress, timeout, cancellation)`.
