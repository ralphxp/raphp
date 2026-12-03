# hello-gui

The file scanner of FRAMEWORK 8.2: a real window driven from PHP, with the work done by a worker process.

```sh
make shim
php examples/hello-gui/main.php [--path=DIR] [--slow]
```

- **Scan** walks the folder in the worker (`src/FilesService.php`): files, folders and bytes are counted as they go, and the window stays responsive the whole time (the master only receives progress).
- **Cancel** stops a scan where it is.
- **Crash the worker** kills the worker process on purpose (SIGKILL). A scan in progress fails with "the worker crashed"; the supervisor starts a new worker within a second, the window never closes, and the screen shows the new worker's process id.
- Closing the window ends the program: the window goes first, then the worker is stopped in order.

`--slow` paces the scan so that there is time to cancel it or crash the worker. `--headless` runs without a window (for tests).

The pieces: `main.php` (the master: supervisor, shim, application), `worker.php` (the worker's entry), `src/FilesScreen.php` and `src/FilesState.php` (the screen), `src/FilesService.php` (the worker's methods). The scenario is tested automatically, headless, in `php/tests/Examples/HelloGuiTest.php`.
