# The clean-container test (plan P6.7)

```sh
bash build/raphp-build.sh --app=examples/hello-gui --layout=single --out=/an/exec/dir
bash build/container-test.sh /an/exec/dir docker.io/library/debian:bookworm-slim docker.io/library/centos:7
```

Each image runs with the binary mounted read-only, **no network**, and nothing else from the project. The script checks that the image has no PHP, that `ldd` finds every library, and that `hello-gui --headless --scan-once --path=/usr/share` starts its master and its worker (the binary started again), scans the folder through the screen and the worker, prints the result and ends with 0.

## Images (your choice of 2026-12-01)

| Image | glibc | Size | Why |
|---|---|---|---|
| `debian:bookworm-slim` | 2.36 | about 75 MB | a current minimal system |
| `centos:7` | **2.17** | 212 MB | the oldest glibc practical to obtain, and exactly the floor the binaries are built for (D21, D69) |

## Result (2026-12-01)

**Both pass.** On both: no PHP; `ldd` finds `libm`, `libc`, `libresolv`, `libpthread`, `libdl`, `librt`, `libutil` and the loader, nothing missing; the shim loaded **from memory**; the worker was ready and exited in order; the scan finished (Debian: 1,255 files in 197 folders; CentOS 7: 3,513 files in 271 folders), exit 0. `objdump -T` on the host: the binary (micro.sfx) and the embedded shim need GLIBC_2.17 at most.

The CentOS 7 run is the first on a real glibc 2.17. It needed the F75 fix: before it, `DescriptorGuard` declared glibc 2.34's `close_range` for FFI, which fails to load on an older glibc, and the worker could not have been started.

## Not covered here

A window: the images have no display server. Real windows were run on your GNOME session (Wayland): the single binary in P6.3 and P6.5, and your live check of hello-gui at Checkpoint 4. Other distributions, architectures than x86_64, and musl systems (not supported: F9).
