# Building PHP and the shim for a standalone binary (plan P6.1)

A standalone Raphp application is `micro.sfx` (PHP's self-executing SAPI) with the application's phar appended, plus the shim `libraphp.so`. All three must run on old Linux systems, so all three are built against the **glibc 2.17** symbol versions (D21, R23).

## PHP: `build/php/build.sh`

```sh
RAPHP_PHP_BUILD_DIR=/a/dir/that/can/run/programs bash build/php/build.sh
```

| Pinned | Value |
|---|---|
| Builder | static-php-cli (`spc`), the binary whose sha256 is in `build/php/spc.sha256` (the one Phase 0 used) |
| Target | `native-native-gnu.2.17`: glibc-dynamic, compiled with Zig 0.17.1 so that no symbol is newer than glibc 2.17 (musl cannot load FFI libraries, F9) |
| PHP | 8.5 (8.5.12 at the time of writing) |
| Extensions | `ffi, pcntl, posix, sockets, mbstring, openssl, zlib, sodium, phar` |
| Output | `buildroot/bin/php` (the CLI) and `buildroot/bin/micro.sfx` |

- The work directory must be on a filesystem that can **run programs**: not the NTFS project disk (F66). The script checks and says so.
- It never runs `spc doctor`, which may try `sudo` (F10). The tools spc needs (Zig, pkg-config) live in `pkgroot/` of the work directory; a rebuild reuses them and the downloads in `downloads/`, and only compiles again.
- Copying a work directory from another disk can drop the execute bits of the tools; the script restores them (the first P6.1 run failed on exactly that: `zig-cc` "cannot create executables").
- spc's last check of OpenSSL connects to a few public hosts; the build needs the network at that moment even with everything cached.
- A full build took **6.2 hours** in Phase 0 on the NTFS disk (the libraries about 20 minutes, PHP the rest).

**The binaries in use (since 2026-12-02):** built by this recipe in `~/.cache/raphp/php-build`, with **ctype and filter added** (eleven extensions): amphp/dns, league/uri-interfaces and daverandom/libdns, which the network packages of P7.0 brought, need them (F84). Started from a copy of the Phase 0 work directory, so only PHP was compiled (about 13 min); `php` 21,005,136 bytes and `micro.sfx` 18,886,664 bytes, both GLIBC_2.17 at most. The copy, from the NTFS disk, had lost the execute bits of the sources' scripts and of the old output; the recipe now restores them.

**Before that (2026-12-01):** those built in Phase 0 by the same spc binary with the same target, PHP version and extensions (`spikes/04-static-php/build.sh`; the recipe differs only in names and comments). Checked: PHP 8.5.12 (NTS, Zig 0.17.1), all nine extensions loaded, `php` 21,002,272 bytes and `micro.sfx` 18,883,784 bytes, **both GLIBC_2.17** at most. A full run of the recipe from an empty work directory was started and stopped on your word (the result would be the same binaries); it has not been done end to end.

## The shim: `make shim-portable` (D69)

```sh
cargo install cargo-zigbuild --locked          # once
make shim-portable ZIG_DIR=/path/to/zig/dir    # or with zig on PATH
```

`cargo zigbuild --release -p raphp-shim --target x86_64-unknown-linux-gnu.2.17`, which links with Zig against glibc 2.17's symbol versions. Output `shim/target/x86_64-unknown-linux-gnu/release/libraphp.so`, its floor recorded next to it (`glibc-floor.txt`). The Zig spc downloaded for PHP (0.17.1) serves.

**Result (2026-12-01):** 11 MB, **GLIBC_2.17** at most (the native `make shim` needs GLIBC_2.43 on this machine); it needs only `libc`, `libm`, `libpthread` and `libdl` (the window system's libraries are opened at run time). Checked working on both backends: the UI soak headless (3,003 events, pass) and `examples/hello-gui` in a real window on GNOME/Wayland, which opened, ran and shut down in order.

Not yet checked: that both run on a system whose glibc **is** 2.17 (an old container image: P6.7).

## Dev builds

`make shim` (native, the newest glibc symbols) stays the development build, and `make shim-test` the test build the PHP tests load. Only a standalone binary needs the portable one.
