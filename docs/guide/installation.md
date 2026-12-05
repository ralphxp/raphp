# Installation

Raphp is an async PHP runtime: one long-running PHP process (the **master**) that never blocks, plus supervised **worker** processes for slow or risky work. It comes with an HTTP and WebSocket server, and it can open native desktop windows without a browser engine. This page gets a working copy on your machine.

> **Note:** Raphp is not published on Packagist yet. Once it is, a new application starts with `raphp new` (or `composer create-project raphp/project`) and installs the framework, `raphp/framework`, into its own `vendor/`. Until then you work from a copy of the repository, and your applications live inside that copy (see [Directory Structure](structure.md)).

## Requirements

| You need | For | Check with |
|---|---|---|
| Linux, macOS or Windows | programs without a window; [what differs per system](systems.md) | `uname -sm`, or `ver` on Windows |
| Linux on x86_64 | programs that open a window, and the packaged executables | `uname -sm` |
| PHP 8.5 (the `php` command) | everything | `php -v` |
| PHP extensions `ffi`, `json`, `mbstring`, `openssl`, `sockets`, `sodium`, `zlib` | everything (`mbstring` for the Markdown library) | `php -m` |
| PHP extensions `pcntl` and `posix` | Linux and macOS: a clean stop on Ctrl+C and the worker's parent check; suggested, not required (they do not exist on Windows: see [Installing](systems.md#installing)) | `php -m` |
| PHP extension `phar` | packaging an application | `php -m` |
| Composer 2 | installing the PHP packages | `composer --version` |
| Rust 1.95 or newer, with `cargo` ([rustup](https://rustup.rs)) | building the shim; only for programs that open a window | `cargo --version` |
| A desktop session on Wayland or X11 | showing a window | `echo $XDG_SESSION_TYPE` |

The **shim** is the small native library (`libraphp.so`) that draws windows. A program with no window, such as an HTTP server, does not need it, nor Rust.

For a window, the shim opens the window system's libraries when it starts: `libwayland-client` and `libxkbcommon` on Wayland, or `libX11`, `libXcursor`, `libXi` and `libxkbcommon-x11` on X11. Every Linux desktop has them.

## Getting the code

Clone the repository, or unpack a copy of it, into a folder of your choice:

```sh
git clone https://github.com/ralphxp/raphp.git raphp
cd raphp
```

Every command on this page runs from that folder, the repository root.

## Installing the PHP packages

```sh
composer install
```

`make install` does the same. Composer stops with a clear message if your PHP lacks one of the required extensions. This installs the development tools too (PHPUnit, PHPStan), which `make fast` and `make test` use.

## Building the shim

Skip this step if you will not open a window.

```sh
make shim
```

It runs `cargo build --release` and writes `shim/target/release/libraphp.so`. The first build takes 5 to 10 minutes; later builds reuse what it compiled. At the end it prints the newest glibc version the library needs, for example `GLIBC_2.43`: the library runs on systems with that glibc or a newer one. To build one that runs on older systems, see [Deployment](deployment.md#the-portable-shim).

## Checking the setup

Run an example. This one needs no shim: a master process calls a worker, shows progress, cancels a job and survives a worker crash.

```sh
php examples/headless-worker/main.php demo
```

```
  [supervisor] reports: started pid 428266
  [supervisor] reports: ready pid 428266
== 1. a job that runs to the end
job: 10 steps (press Ctrl-C to cancel)
  [#.........] 1/10
  ...
  [##########] 10/10
job finished in 1.51 s, done by worker pid 428266
...
```

Logs go to stderr; add `2>/dev/null` to see only the output above. The program exits with code 0.

If you built the shim, this runs the window example without a window (the shim's headless backend). It scans a folder in a worker and prints the result as JSON:

```sh
php examples/hello-gui/main.php --headless --scan-once --path=/usr/share 2>/dev/null
```

```
{"path":"/usr/share","files":295499,"folders":23934,"bytes":7467839329,"status":"Done in 4.4 s. Largest file: code.","failed":false}
```

Drop `--headless --scan-once` to see the real window.

## The examples

| Command | What it shows |
|---|---|
| `php examples/headless-worker/main.php demo` | a master and a worker: progress, cancellation, a crash and a restart |
| `php examples/http-server/main.php` | a JSON API, static files and a WebSocket feed on `http://127.0.0.1:8080`, with workers |
| `php examples/http-server/main.php --self-check` | the same server testing itself over loopback, then exiting |
| `bin/raphp self-check --app=examples/web-app` | a whole site in the template's layout (sign-up, login, forms, signed links), testing itself |
| `php examples/hello-gui/main.php` | a window that scans a folder in a worker (needs the shim) |
| `php examples/docs-site/main.php` | this documentation as a website on `http://127.0.0.1:8090` |

Each example folder has a `README.md` that says what to try. Stop a server with Ctrl-C.

## Running the project's checks

```sh
make fast     # formatting, static analysis and the quick tests
make help     # every other command
```

## Next steps

- [Your First Application](first-application.md): `bin/raphp new apps/hello`, then a route and a worker, step by step.
- [Directory Structure](structure.md): where things are, and where your application goes.
- [The Event Loop](event-loop.md): the one rule of Raphp code, "do not block".
