# Packing an application into a phar (plan P6.2)

```sh
bash build/phar/build.sh        # -> dist/hello-gui.phar, with the portable shim inside if `make shim-portable` was run
php dist/hello-gui.phar         # runs, from any folder
```

## Box

Box 4.7.1 (box-project/box), downloaded once into `build/cache/box.phar` and checked against `build/box/box.sha256`; it is not a Composer dependency, so its own dependencies never mix with the project's. To fetch it:

```sh
gh release download 4.7.1 --repo box-project/box --pattern box.phar --dir build/cache
(cd build/cache && sha256sum -c ../box/box.sha256)
```

## What the script does

1. **Stage.** Copies into `build/cache/stage-hello-gui/` exactly what the phar needs: `php/src`, `examples/hello-gui`, `shim/include/raphp.h`, `composer.json` and `composer.lock`. The example's namespace moves from the development autoload into the real one.
2. **`composer install --no-dev --classmap-authoritative`** there: no development package goes in (no PHPUnit, PHPStan, PHP-CS-Fixer), and every class is found from a class map.
3. **`box compile`** with `build/phar/hello-gui.box.json`: no compression, no requirement checker (micro has nothing to check against), the autoloader as Composer made it.

Result (2026-12-01): 2.4 MB, 639 files, built in about 6 seconds. Packages inside: amphp, revolt, monolog, php-di (and laravel/serializable-closure, which it needs), psr, Composer's autoloader.

## One program, two roles

The supervisor starts a worker as **the same program again** with `--role=worker` (`SelfCommand`, D19). The application's entry therefore serves both roles: `examples/hello-gui/main.php` runs `worker.php` when it sees `--role=worker`, and is the master otherwise. Under plain PHP the program to start again is the entry script, or the phar when packed (`Phar::running(false)`); in a standalone binary it is the binary itself (P6.4).

## The shim

A native library cannot be loaded from inside a phar directly (`dlopen` needs a file). Since P6.5 the phar carries the shim and loads it through a memory file (`docs/build/binary.md`); without one inside, it looks for `libraphp.so` next to the phar. The C header is read from inside the phar.

## Tested

`php/tests/Examples/PharBuildTest.php` builds the phar, copies it with a shim to a folder outside the repository, runs it headless, waits for the worker (started from inside the phar) to be ready, sends SIGTERM, and checks: exit code 143, the UI closed before the worker drained, the worker exited, no error, no development package inside. By hand: the same with a real window.
