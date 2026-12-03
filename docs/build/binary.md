# The standalone binary (plans P6.3 and P6.4)

```sh
bash build/phar/build.sh                                                     # dist/hello-gui.phar
RAPHP_PHP_BUILD_DIR=/the/php/build/dir bash build/binary/build.sh dist/hello-gui.phar /an/exec/dir/hello-gui
/an/exec/dir/hello-gui                                                       # one file: the shim is inside (P6.5)
```

`build/binary/build.sh` appends the application's phar to `micro.sfx` (PHP's self-executing SAPI, from `build/php/build.sh`) with `spc micro:combine`, and bakes `build/binary/raphp.ini` into it. The output must be written where programs can run (not the NTFS project disk).

## Baked settings (`build/binary/raphp.ini`)

| Setting | Value | Why |
|---|---|---|
| `ffi.enable` | 1 | defensive: PHP's default `preload` already allows `FFI::cdef` in micro (D20) |
| `display_errors` | stderr | stdout belongs to the program |
| `error_reporting` | `E_ALL` | |
| `zend.assertions` | -1 | assertions compiled out, as in production |

Only startup settings; `memory_limit` stays at PHP's 128M, which P2.13's measurements cover (F49). Checked by combining a probe script with the same file: `ffi.enable=1`, `display_errors=stderr`, `error_reporting=30719`, `zend.assertions=-1`, `PHP_SAPI` `micro`, `PHP_BINARY` empty (F13).

## Result (2026-12-01)

`hello-gui`: **21.3 MB** (micro.sfx 18.9 MB + the phar 2.4 MB), needs GLIBC_2.17 at most, plus the 11 MB shim beside it. Run with `PATH=/nonexistent` (no PHP anywhere): the master started its worker as **the binary itself** (`/proc/<pid>/exe` of the worker is the binary; its command line `hello-gui --role=worker --name=files --parent-pid=...`), the worker was ready in 0.1 s, and SIGTERM stopped both in order. With a real window too. `php/tests/Examples/BinaryBuildTest.php` repeats it automatically when `RAPHP_PHP_BUILD_DIR` (and `RAPHP_MICRO`) are set, and is skipped otherwise.

## Both roles from one executable (P6.4)

An application's one entry checks `WorkerArguments::isWorker($argv)` first (the same rule as the worker's own parser: the last `--role=` wins) and runs as a worker or as the master. In the binary, `SelfCommand` gives the binary itself (`/proc/self/exe`; `PHP_BINARY` is empty in micro, D19), so a worker is `hello-gui --role=worker --name=files --parent-pid=<master>`. **A master killed with SIGKILL** (no shutdown at all) leaves no worker: by hand the worker was gone about 100 ms later; `BinaryBuildTest::testAWorkerDoesNotOutliveAMasterKilledWithSigkill` requires it within 2 s. Both safeguards of P2.9 work inside micro: the parent-death signal (set through FFI) and the end of the worker's channel.

## The shim inside (P6.5)

`build/phar/build.sh` puts the portable shim (`make shim-portable`) into the phar at `shim/lib/libraphp.so`, with its sha256 beside it; `RAPHP_EMBED_SHIM` names another library, or `none`. At run time `Raphp\Ui\Ffi\ShimLocator` loads it:

1. The bytes are checked against the embedded sha256 (a damaged package is refused, saying so), put in a **memory file** (`Raphp\Runtime\Libc\MemoryFile`: `memfd_create` through `syscall()`, close-on-exec) and loaded from `/proc/self/fd/N`; the descriptor is closed after loading (the library stays mapped). Nothing is written to a disk.
2. If a memory file cannot be made (an old kernel, another architecture), `libraphp.so` next to the package is used, **only if its sha256 is the embedded one**: opened once, hashed through that descriptor and loaded through it (`/proc/self/fd/N`), so nothing can be put in its place in between (P8.4).
3. **A bundle** carries the checksum only: `libraphp.so` next to it is read once, must match, and is loaded from a memory file made of those bytes (P8.4).
4. A package built with `RAPHP_EMBED_SHIM=none` (no shim, no checksum) uses `libraphp.so` next to it as it is. Without a shim and without `none`, the build stops (P8.4): a package that loads any library next to it is made only on purpose.

A shim next to a package is never loaded when it, or its folder, can be changed by other users or belongs to another user (root excepted). The memory file is sealed once filled (no one can write to it, even through `/proc`). The checksum lives in the package with what it checks: it catches damage and stray files, not someone who can rewrite the package itself (`docs/SECURITY_REVIEW.md`, X4).

It logs where the shim came from (`the shim is loaded {"from":"memory"}`).

**Result (2026-12-01):** `hello-gui` is **one file of 32.5 MB** (micro 18.9 MB, the application 2.4 MB, the shim 11 MB), GLIBC_2.17. Run from a folder holding only the binary, with no PHP on the PATH: the shim came from memory, **a real window opened** (the shim mapped from `memfd:raphp-shim` in `/proc/<pid>/maps`), the worker (the binary again) was ready, no memory-file descriptor stayed open, and SIGTERM stopped everything in order. `BinaryBuildTest` and `PharBuildTest` check the embedded path automatically (with the release build embedded).

**Found on the way:** F75: `DescriptorGuard` declared glibc's `close_range` wrapper (2.34) for FFI, which resolves every declared function when it loads, so on a glibc older than 2.34 starting any worker would have failed; it now uses `syscall()` too. F76: PHP's own file functions cannot open a memory file's `/proc/self/fd/N` link (they resolve it to `/memfd:... (deleted)`); `dlopen` and `stat` can, which is all the loader needs.

