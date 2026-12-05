# The build command (plan P6.6)

With Phase 5 deferred (your order of 2026-12-01), the build command is a script rather than `rlm build`:

```sh
bash build/raphp-build.sh --app=examples/hello-gui --layout=single --out=/a/dir/that/can/run/programs
```

## The application

The application's folder holds its code, an entry script that serves both roles (`WorkerArguments::isWorker`, P6.4), and `build.json`:

```json
{
    "name": "hello-gui",
    "entry": "main.php",
    "autoload": { "Raphp\\Examples\\HelloGui\\": "src/" }
}
```

An application in the skeleton's shape (`bootstrap/app.php`, D99) may leave `entry` out: the build writes `raphp-main.php` at the package's root, the `raphp` launcher pointed at the application inside the package (`serve` when no command is given), and makes it the main. Its `.env` is removed from the staging copy unless `"env": true`; with `true` it is named to Box, which leaves out dot files on its own.

`name` and `entry` are plain file names (a name that would write outside the output folder is refused); `autoload` is the application's PSR-4 namespaces, made real autoloads in the package; `exclude` (optional) lists Composer packages the application does not use, which are left out of the package (removed from the staging copy, the other locked versions kept). An installed package is carried by every package that does not exclude it, even if never loaded. `require` (optional) lists **development** packages of the repository's `composer.json` that the application needs at run time; they are made requirements of the staging copy only, at their locked versions (D97: Raphp itself requires only Revolt and the PSR interfaces since P10.12; `docs-site` brings in `league/commonmark` this way). A package not in `require-dev` is refused.

## Layouts

| `--layout` | Output | Runs on | The shim |
|---|---|---|---|
| `single` (default) | one executable `<out>/<name>` | Linux with glibc 2.17 or newer, no PHP | inside, loaded from memory |
| `bundle` | a folder `<out>/<name>/` with the executable and `libraphp.so` | the same | beside the executable, checked against the checksum the executable carries (P8.4) |
| `phar` | `<out>/<name>.phar` | an installed PHP 8.5 with the nine extensions | inside, loaded from memory |

The single file is the simplest to hand over. The bundle keeps the shim as a separate file: a system that does not allow memory files (or a person who wants to see what is loaded) has it as an ordinary library, and it can be replaced only by the same build (its checksum is in the executable, P8.4).

## What it does

Stages the framework (`php/src`), the application (at the same relative path as in the repository, so its own relative paths keep working), the shim's header and the Composer files; installs the dependencies with `--no-dev --classmap-authoritative`; puts the shim inside (`RAPHP_EMBED_SHIM`, default the portable build; a missing one stops the build unless it is `none`) except for a bundle, which carries the shim's checksum only; compiles the phar with Box (configuration generated from `build.json`); for an executable, appends it to `micro.sfx` with `build/binary/raphp.ini` baked in (`spc micro:combine`).

It needs Box (`docs/build/phar.md`) and, for `single` and `bundle`, the PHP build (`RAPHP_PHP_BUILD_DIR`, `docs/build/php.md`). An executable must be written where programs can run.

For `single` and `bundle` it checks that the PHP it packs has every extension (`ext-*`) the packed packages and the application require, using the PHP CLI built by the same recipe (`buildroot/bin/php` next to `micro.sfx`, or `RAPHP_PHP_CLI`), and stops naming each missing one and who needs it (F84). Without that CLI it says the check was skipped.

## Result (2026-12-01)

All three layouts of hello-gui built and ran headless with no PHP on the PATH (the phar under the installed PHP): `single` 32.5 MB, shim from memory; `bundle` 21.3 MB plus the 11 MB shim, shim from beside; `phar` 13.6 MB, shim from memory. Each worker was ready and each stopped in order on SIGTERM. `BuildCommandTest` checks the refusals, the phar's contents and a bundle run; `BinaryBuildTest` and `PharBuildTest` run through the same command (`build/phar/build.sh` is now a shortcut for `--layout=phar`).
