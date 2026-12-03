# Permissions model for workers (design, plan P8.2)

**Status:** a design for your decision (D83, proposed). Nothing here is built. FRAMEWORK 12 says workers are not sandboxed in the MVP; this page says what a worker should be allowed to touch, how Linux can enforce it, what was measured on this machine, and what is proposed.

## 1. What is being protected, from what

A worker is where an application does risky work: parsing a file a user dropped in, decoding an image, reading an HTTP body, unpacking an archive. If that code is exploited, the attacker runs as the user, with everything the user can reach: their files, their network, their desktop session.

| In scope | Out of scope |
|---|---|
| a worker taken over through the data it handles: limit what it can read, write, connect to and start | the master (it holds the window and the user's trust; it is never restricted) |
| keeping one worker's compromise from becoming the user's whole account | another process of the same user attacking Raphp (same-uid trust boundary, FRAMEWORK 12) |
| | root, the kernel, side channels |

## 2. What a worker needs today

From the worker runtime as built (Phases 2 and 6):

| Need | Why |
|---|---|
| its inherited IPC socket (a descriptor, no path) | to talk to the master |
| stderr | logging |
| read the application: the source tree or the phar, `vendor/` (or the single binary itself) | autoloading |
| read the system libraries (`/usr`, `/lib64`) and parts of `/etc` (`hosts`, `resolv.conf`, `ssl/`, `localtime`) | PHP itself, DNS, TLS, time zones |
| create memory files (`memfd_create`, P6.5) and call `syscall`, `prctl`, `fcntl` through FFI | descriptor hygiene, parent-death signal |
| read the master's blobs (P8.3), today through `/proc/PARENT/fd/N` | large payloads; **not possible under Landlock** as built (F91) |
| a temporary directory | many libraries expect one |
| whatever the application's own work needs: a documents folder, a cache, a TCP port, a program to run | declared per worker |

## 3. The mechanisms, with what was measured

Measured on this machine (Fedora, kernel 7.3, Landlock ABI 11) with throwaway scripts (scratchpad, not project code), from the system PHP 8.5 and from the standalone PHP of P6.1 alike.

### 3.1 Landlock (unprivileged, per process)

A process restricts itself and every process it starts afterwards; no privilege is needed, only `PR_SET_NO_NEW_PRIVS`. PHP can do it through FFI with four calls (`syscall` 444, 445, 446 and `prctl`), as Raphp already calls `syscall` and `prctl` (D51, P2.11).

Measured after a worker-like process restricted itself (full access below one directory; read and execute below `/usr`, `/lib64`, `/etc`; TCP bind and connect handled; abstract Unix sockets and signals scoped):

| Action | Result |
|---|---|
| read and write inside its directory | allowed |
| read `/etc/hostname` | allowed (read rule) |
| write `/tmp/...` | **refused** |
| read `~/.bashrc` | **refused** |
| TCP connect to `127.0.0.1:22` | **refused** |
| run `/usr/bin/true` | allowed (execute rule) |
| a socket pair opened **before** the restriction (the IPC channel) | still works |
| a file opened before the restriction, outside every rule | **still writable**: Landlock checks at open, so restrict before opening anything |
| a child started afterwards writing `/tmp` | **refused**: the restriction is inherited |
| **`systemd-run --user touch /tmp/x` through the session bus** | **succeeded, and the file appeared**: the D-Bus session bus (a Unix socket at `/run/user/UID/bus`) asked systemd to start a process outside the sandbox (F89) |
| the same, with the 17th filesystem right (bit 16, accepted by this kernel) also handled | **refused**: connecting to the bus fails with "Operation not permitted"; a new socket pair inside the process still works |
| reading the master's memory file through `/proc/PARENT/fd/N` (a blob, P8.3), even with `/proc` in the read rules | **refused**: a process in a Landlock domain may not look into one outside it (F91). Blobs in a restricted worker need the descriptor passed over the IPC socket instead |

So Landlock is strong and cheap, **but on a desktop it is escapable through the session bus unless the Unix-socket right is handled**, and that right exists only on recent kernels (which ABI introduced it is to be checked against the kernel's documentation before building; this kernel accepts it at ABI 11). Two more limits, from Landlock's design:

- **network:** only TCP bind and connect; UDP, raw and netlink sockets are not covered (a compromised worker could still send UDP, DNS included);
- **availability:** Linux 5.13 and later, and the distribution must enable it. The supported floor (CentOS 7, glibc 2.17) runs kernel 3.10: no Landlock at all. The rights grow with the ABI version, so enforcement is "what this kernel can do".

### 3.2 seccomp (unprivileged, per process)

A BPF filter over system call numbers and their integer arguments; also inherited. It complements Landlock where Landlock is blind: refuse `socket()` for `AF_INET`/`AF_INET6` datagram and raw sockets, `AF_NETLINK`, `AF_PACKET`; refuse `ptrace`, `process_vm_readv`/`writev`, `bpf`, `perf_event_open`, `keyctl`, `mount`, `io_uring_setup`. A **deny-list** of that kind is small; an allow-list for PHP (and every extension, FFI included) would be long and break with each PHP or glibc release. Needs the filter written per architecture (x86_64, aarch64). **Not spiked**: possible through FFI (`prctl(PR_SET_SECCOMP)` with a `sock_fprog`), but unmeasured.

### 3.3 Separate users

Strong isolation, but it needs root or a setuid helper to switch users. A desktop application installed per user has neither. **Rejected.**

### 3.4 Namespaces (bubblewrap, `unshare`)

Strong: a private mount view (hide the home folder entirely), no network, no bus. Needs unprivileged user namespaces (allowed here, `max_user_namespaces` 63105; off by default on RHEL/CentOS 7, restricted by AppArmor on recent Ubuntu) and either an external tool (`bwrap`) or much more code. **Not for v0.1**; possibly later as an option when `bwrap` is present.

## 4. Proposal (D83, for your decision)

1. **A declaration per worker**, in `WorkerDefinition`: `permissions: new WorkerPermissions(read: [...], write: [...], execute: [...], tcpConnect: [ports], tcpBind: [ports])`, with paths that may use placeholders (`{app}`, `{temp}`, `{cache}`). The default, when a definition says nothing, is **today's behaviour (no restriction)**, so nothing that works now breaks.
2. **A restricted default to opt into**, `WorkerPermissions::minimal()`: read `{app}`, the system libraries and `/etc`; write a temporary directory of the worker's own; no TCP; no Unix sockets but the inherited one; signals and abstract sockets scoped. The examples would use it.
3. **Enforced by the worker on itself with Landlock**, in the worker runtime, after the handshake with the master and before any application code is loaded (Landlock checks at open, so nothing sensitive may be open by then; the IPC socket is inherited and keeps working).
4. **What the kernel cannot do is said, not hidden.** A policy `enforce: Required | BestEffort` (default `BestEffort`): with `BestEffort`, a worker logs once which rights its kernel could not apply (no Landlock; no TCP rules; no Unix-socket right, **so the session bus stays reachable**); with `Required`, a worker whose kernel cannot apply all of them does not start, and the supervisor reports why. The master never restricts itself.
5. **seccomp later**, as a second stage for what Landlock does not cover (UDP and raw sockets, `ptrace` and kin), after a spike measures it. Namespaces and separate users are not planned.
6. **Tests when built** (the measurements above, made into tests): every refusal, the bus escape closed where the kernel can and reported where it cannot, the inherited IPC socket working, children inheriting the restriction, and the `Required` refusal on a kernel without Landlock (the CentOS 7 container shares this host's kernel, so that case needs a test seam rather than an old kernel).

### Questions for you

- Is opt-in right for v0.1 (the default stays unrestricted), or should new applications get `minimal()` unless they ask for more?
- `BestEffort` as the default enforcement, or `Required`?
- Build it now (a step of about size M after P8.3), or record the design and build it after v0.1?
