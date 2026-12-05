# Deployment

`build/raphp-build.sh` turns an application folder into something you can hand to someone else: a **phar** that runs on their PHP, or a **single executable** that needs no PHP at all. This page packs `apps/hello` from [Your First Application](first-application.md); the examples pack the same way.

## The three layouts

| `--layout` | You get | It runs on | Needs to build |
|---|---|---|---|
| `phar` | `<out>/<name>.phar` | Linux with PHP 8.5 and the [required extensions](installation.md#requirements) | Box |
| `single` (default) | one executable `<out>/<name>` | Linux x86_64 with glibc 2.17 or newer; no PHP | Box, the packaging PHP |
| `bundle` | a folder `<out>/<name>/` with the executable and `libraphp.so` beside it | the same as `single` | Box, the packaging PHP |

Start with `phar`: it needs only Box and takes about 15 seconds.

## Describing the application: `build.json`

The application folder must be inside the repository and hold a `build.json`. For `apps/hello` from
[Your First Application](first-application.md), which is one `main.php` and no classes, this is all it needs. Save it
as `apps/hello/build.json`:

```json
{"name": "hello", "entry": "main.php"}
```

If the application has classes in `src/`, add their namespace under `autoload`, as it is mapped in the
repository's `composer.json` ([Directory Structure](structure.md#classes-src)):

```json
{"name": "hello", "entry": "main.php", "autoload": {"Acme\\Hello\\": "src/"}}
```

An application made from the project template (`raphp new`, with `bootstrap/app.php`) names no entry: the `raphp`
launcher becomes the package's entry, and running the package with no command serves the application
(`./app`, or `php app.phar`; `./app help` lists the commands). The template's `build.json` is only:

```json
{"name": "app", "autoload": {"App\\": "app/"}}
```

Its `.env` is left out of the package: it holds the values of the machine it was written on, often secrets. Give the
values to the packed program in its environment (`APP_KEY=... ./app`), which wins over a `.env` anyway, or add
`"env": true` to pack the file.

### Every key

For reference, a `build.json` that uses every key:

```json
{
    "name": "hello",
    "entry": "main.php",
    "autoload": {
        "Acme\\Hello\\": "src/"
    },
    "require": ["league/commonmark"],
    "include": ["docs/guide"]
}
```

| Key | Required | What it does |
|---|---|---|
| `name` | yes | the output's file name; a plain file name (letters, digits, `.`, `_`, `-`) |
| `entry` | yes, unless the folder has `bootstrap/app.php` | the entry script, a plain file name in the folder; without it, the `raphp` launcher is the entry |
| `env` | no | `true` packs the folder's `.env`; left out otherwise |
| `autoload` | no | your PSR-4 namespaces, relative to the folder; they become real autoloads in the package |
| `exclude` | no | Composer packages your application does not use; they are left out. Every installed package is packed unless you exclude it |
| `require` | no | development packages (`require-dev` of `composer.json`) your application needs at run time; they are packed too. Raphp itself needs only Revolt and the PSR interfaces |
| `include` | no | files or folders of the repository the application reads at run time, packed at the same path (`docs-site` packs the docs this way). Plain relative paths; not `vendor`, `php`, `shim` or `composer.*`; no symbolic links |

### The entry serves both roles

A packed program starts its workers by running **itself** again with `--role=worker`. So the master registers **its own entry script** as the worker's command, and the package itself once packed:

```php
$phar = Phar::running(false); // non-empty when this runs packed
$supervisor->register(new WorkerDefinition('primes', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));
```

The entry checks `WorkerArguments::isWorker($argv)` first and, in a worker, `require`s `worker.php` (`apps/hello` keeps its worker code in `main.php` instead). `SelfCommand::resolve()` gives `php main.php` from the repository, `php hello.phar` for a phar, and the executable alone for a single executable. Registering `worker.php` as a command of its own works from the repository, but not once packed: the package has only one way in.

The relative `require __DIR__ . '/../../vendor/autoload.php'` keeps working, because the package keeps your folder at the same place relative to `vendor/`.

## Getting Box

The build uses [Box](https://github.com/box-project/box) 4.7.1, checked against `build/box/box.sha256`. Fetch it once:

```sh
mkdir -p build/cache
curl -fL -o build/cache/box.phar https://github.com/box-project/box/releases/download/4.7.1/box.phar
(cd build/cache && sha256sum -c ../box/box.sha256)        # must print: box.phar: OK
```

## Building a phar

```sh
RAPHP_EMBED_SHIM=none bash build/raphp-build.sh --app=apps/hello --layout=phar --out=dist
```

```
== stage apps/hello (phar)
== composer install --no-dev
== box compile
== done: dist/hello.phar
```

Run it from any folder. It holds the framework, your application, the Composer packages it needs and, if you asked for one, the shim:

```
$ php dist/hello.phar 2>/dev/null
listening on http://127.0.0.1:8080 (master pid 429239)
```

```
$ curl http://127.0.0.1:8080/primes/1000000
{"limit":1000000,"primes":78498,"worker":429242}
```

A window application carries the shim inside the package. If you have not built the portable shim (below), name
the one `make shim` built:

```sh
RAPHP_EMBED_SHIM=$PWD/shim/target/release/libraphp.so \
    bash build/raphp-build.sh --app=examples/hello-gui --layout=phar --out=dist
php dist/hello-gui.phar
```

That package runs on your machine and on systems with a glibc at least as new. To hand it to others, build the
portable shim and leave `RAPHP_EMBED_SHIM` unset ([Choosing the shim](#choosing-the-shim)).

The package also contains `composer.json` and `composer.lock` as they are, with the `authors` field. Anyone with the package can read them.

## Choosing the shim

`RAPHP_EMBED_SHIM` says which shim goes inside:

| Value | Packs | Use it for |
|---|---|---|
| unset | the portable shim, `shim/target/x86_64-unknown-linux-gnu/release/libraphp.so`; the build stops if it is missing | a window application you hand to others: it runs on any system with glibc 2.17 or newer. Building it needs Zig ([below](#the-portable-shim)) |
| a path, such as `$PWD/shim/target/release/libraphp.so` | that library | a quick build; it runs only where the glibc is as new as on your machine |
| `none` | no shim | a program without a window |

A packed window application must load the shim it carries. `examples/hello-gui/main.php` does it with `ShimLocator`, which checks the shim against the checksum packed with it and loads it from memory. See [Windows and Screens](windows.md).

### The portable shim

`make shim` builds against your machine's glibc. For a shim that needs glibc 2.17 at most, install [Zig](https://ziglang.org) 0.17.1 and `cargo-zigbuild`, then:

```sh
cargo install cargo-zigbuild --locked
make shim-portable ZIG_DIR=/path/to/zig        # or with zig on your PATH
```

## Building a single executable

A single executable is the phar joined to `micro.sfx`, a PHP built to run the code appended to it.

### The packaging PHP

```sh
RAPHP_PHP_BUILD_DIR=$HOME/.cache/raphp/php-build bash build/php/build.sh
```

It builds PHP 8.5 for glibc 2.17 with [static-php-cli](https://github.com/crazywhalecc/static-php-cli), with the extensions `ffi`, `pcntl`, `posix`, `sockets`, `mbstring`, `openssl`, `zlib`, `sodium`, `phar`, `ctype` and `filter`. The output is `buildroot/bin/php` and `buildroot/bin/micro.sfx` in that folder.

- The folder must be on a disk that can run programs (not `noexec`, not NTFS). The script checks.
- It downloads sources and its own tools, so it needs the network. The first build takes hours; later builds reuse the downloads.
- It expects the static-php-cli binary at `$RAPHP_PHP_BUILD_DIR/spc` (or `RAPHP_SPC`), and checks it against `build/php/spc.sha256`.

> **Warning:** the pinned static-php-cli binary (version 2.8.6) is not on that project's release page, so you cannot download it today. Without it, `build/php/build.sh` stops, and you can build phars only. Using another version means changing the pin in `build/php/spc.sha256`, and checking the result.

### Build and run

```sh
RAPHP_PHP_BUILD_DIR=$HOME/.cache/raphp/php-build \
    bash build/raphp-build.sh --app=apps/hello --layout=single --out=$HOME/apps
$HOME/apps/hello
```

`--out` must also be on a disk that can run programs. Before packing, the build checks that the packaging PHP has every extension your packages require, and names any that are missing. `http-server` packed this way is a 25 MB file.

`--layout=bundle` makes `$HOME/apps/hello/` with the executable and `libraphp.so` beside it. The executable carries the shim's checksum and refuses a shim that does not match.

The other variables: `RAPHP_MICRO` names another `micro.sfx`, and `RAPHP_PHP_CLI` another PHP to check extensions against.

## Testing on other systems

```sh
bash build/container-test.sh $HOME/apps docker.io/library/debian:bookworm-slim docker.io/library/centos:7
```

It runs the executable in each image with Podman, with no network and no PHP, and checks that it scans a folder through its worker. CentOS 7 has glibc 2.17, the oldest supported.

> **Note:** the script is written for `hello-gui`: it looks for an executable named `hello-gui` and runs its `--headless --scan-once` mode. For your own application, use it as a model.

## When the build stops

| Message | What to do |
|---|---|
| `no apps/hello/build.json (name, entry, autoload)` | add `build.json` to the folder; `--app` is relative to the repository |
| `build.json: "name" must be a plain file name` | use letters, digits, `.`, `_`, `-` only |
| `the entry apps/hello/main.php does not exist` | fix `entry` |
| `Box is missing or not the pinned one` | fetch Box as above and check its sum |
| `no shim at ...` | run `make shim-portable`, or set `RAPHP_EMBED_SHIM` to a shim or to `none` |
| `set RAPHP_PHP_BUILD_DIR to the PHP build directory` | `single` and `bundle` need the packaging PHP |
| `no micro.sfx at ...` | run `build/php/build.sh`, or set `RAPHP_MICRO` |
| `spc at ... is not the pinned one` | the static-php-cli binary differs from the pin (see the warning above) |
| `the PHP build lacks extensions the application needs` | exclude the packages that need them, or add the extensions to `build/php/build.sh` and build PHP again |
| `--layout is single, bundle or phar` | fix `--layout` |

More detail on each step: [`../build/`](../build/build.md).
