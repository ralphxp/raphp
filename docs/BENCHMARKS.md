# Raphp benchmarks: soak and performance baseline

Step P2.13, 2026-11-07. This is the record of what was measured, on what, and what it does and does not show. Numbers are from one machine under ordinary desktop load, so treat the speeds as an order of magnitude. The memory numbers repeat closely; the speeds do not (see "How much to trust this").

## How to run it

```
make bench                                          # the full run, about 45 s (not part of `make check`)
php tools/bench/bench.php --json=out.json           # the same, with the raw numbers saved
php tools/bench/bench.php --large-concurrency       # only: several large messages in flight at once
php tools/bench/bench.php --quick                   # a smoke test of the script (a test runs this one)
```

The script starts a real master (this process, using the `Supervisor` and its normal call path), starts one real worker process (`tools/bench/worker.php`, on the real `WorkerRuntime`, with the heartbeat on at 2 s), and exits with 1 if a memory tolerance is exceeded.

Memory is read from `/proc/<pid>/status` (`VmRSS`, `VmHWM` for the peak, `RssAnon` for the private part; the plan named `/proc/self/statm`, which holds the same total but needs the page size) and from `memory_get_usage()` on both sides. `gc_collect_cycles()` runs before every sample, so garbage waiting for the collector is not counted as a leak.

## Machine

| | |
|---|---|
| CPU | Intel Core i5-6300U @ 2.40 GHz (2 cores, 4 threads), a laptop |
| RAM | 15.5 GiB |
| Kernel | Linux 7.2.9 (Fedora 44) |
| PHP | 8.5.12 CLI, opcache on, JIT disabled, no xdebug, `memory_limit` 128M (php.ini) |
| Load | A desktop session (GNOME, VS Code) was running. Load average at the start of the final run: 2.78 / 2.01 / 1.67 on 4 threads |

## The tolerance, and when it was fixed

I fixed these before the first run:

- **Soak:** after a warm-up of the first 10% of the calls, the growth of **resident memory** must be at most **4 MiB** and the growth of **`memory_get_usage()`** at most **256 KiB**, on each side (master and worker), over the remaining 45,000 calls.
- Private resident memory is held to the same 4 MiB.

Added after the first full run, which had passed A to F: the **plateau check (G)** and the **`--large-concurrency` mode (L)**. They came from two things the first run raised: the master's resident memory ended 16 MiB above where it started after the bursts, and I wanted to know whether that was a level or a leak. G repeats the bursts twice more and requires the second repeat to add at most the same tolerances. The first run's numbers were close to the final run's.

## Results

### A. Soak: 50,000 sequential round trips (the one-call-at-a-time workload)

| | |
|---|---|
| Throughput | 5,918 calls/s (8.4 s) |
| Latency (ms) | p50 0.163, p95 0.272, p99 0.364, max 2.685 |

Memory every 5,000 calls (the table is in the script's output; this is its first and last row):

| After | Master RSS | Master private | Master usage | Worker RSS | Worker private | Worker usage |
|---|---|---|---|---|---|---|
| 5,000 (warm) | 56.6 MiB | 15.5 MiB | 2,402 KiB | 55.7 MiB | 14.8 MiB | 968 KiB |
| 50,000 | 56.7 MiB | 15.6 MiB | 2,409 KiB | 55.7 MiB | 14.8 MiB | 968 KiB |

| Growth over the last 45,000 calls | Measured | Tolerance | |
|---|---|---|---|
| Master resident | +144 KiB | 4,096 KiB | pass |
| Worker resident | +0 KiB | 4,096 KiB | pass |
| Master private | +80 KiB | 4,096 KiB | pass |
| Worker private | +0 KiB | 4,096 KiB | pass |
| Master `memory_get_usage()` | +7,024 B | 262,144 B | pass |
| Worker `memory_get_usage()` | +16 B | 262,144 B | pass |

The master's PHP-level growth is about 0.15 bytes per call, which is noise; there is no leak that shows at this scale. **This does not prove there is none at 10 million calls**; it shows none at the scale the plan asked for.

### B. Concurrency: 20,000 calls at each level

| In flight | Calls/s | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|
| 1 | 5,689 | 0.166 | 0.288 | 0.361 | 2.6 |
| 4 | 10,387 | 0.366 | 0.576 | 0.777 | 2.3 |
| 16 | 14,534 | 0.923 | 1.976 | 3.165 | 5.8 |
| 64 (the cap) | 17,511 | 2.634 | 8.255 | 12.444 | 32.1 |
| 256 | 18,464 | 13.329 | 17.259 | 20.851 | 25.2 |
| 1000 (the waiting list is 1,024) | 12,449 | 63.871 | 140.967 | 164.148 | 170.2 |

Throughput stops growing near 64 to 256 in flight, where master and worker are both busy; more concurrency then only adds waiting. After all levels the master's resident memory was 12 MiB higher than before them, its `memory_get_usage()` 0.8 MB higher, and the worker's unchanged. The plateau check (G) says what that 12 MiB is.

### C. Large payloads (a string echoed: sent, then received)

The line limit is 8 MiB. "PHP peak" is `memory_get_peak_usage(true)`, which only rises, so a row also contains the earlier rows (the master's peak was already 28 MiB after the concurrency levels).

| Payload | Reps | Median ms | MiB/s (both ways) | Master PHP peak | Worker PHP peak |
|---|---|---|---|---|---|
| 1 KiB | 300 | 0.176 | 11.1 | 28 MiB | 4 MiB |
| 64 KiB | 200 | 1.520 | 82.2 | 28 MiB | 4 MiB |
| 1 MiB | 40 | 19.631 | 101.9 | 38 MiB | 12 MiB |
| 4 MiB | 20 | 118.541 | 67.5 | 52 MiB | 24 MiB |
| 7 MiB | 12 | 182.718 | 76.6 | 68 MiB | 39 MiB |
| 8 MiB minus 4 KiB | 8 | 196.717 | 81.3 | 74 MiB | 44 MiB |

- A message needs about **6 times its size** in PHP memory on the master and about **5.5 times** on the worker, while it passes through (the JSON text, the line, the buffer, the decoded value). So an 8 MiB message needs roughly 48 MiB of headroom, and the default `memory_limit` of 128M leaves about a factor of 2.5.
- A 9 MiB payload is refused with `E_PAYLOAD_TOO_LARGE` and the connection still works afterwards.
- After the largest payloads and 1,000 small calls the master's resident memory was 70.9 MiB (boot: 55.9) and the worker's 57.3 MiB (boot: 55.6), with `memory_get_usage()` back to 2.1 MiB and 0.97 MiB: the PHP allocator keeps freed memory for reuse and does not give it all back to the system.

### D. Small calls while a 7 MiB echo is in flight (the R19 numbers)

8 transfers of 7 MiB (median 200 ms each). 8 small calls completed during them, with latency p50 **152 ms**, p95 176 ms (idle p50: 0.163 ms).

So a message that shares the stream with a large one waits for it: about 25 ms per MiB on this machine, at most about 0.2 s at the 8 MiB limit. This is the head-of-line delay the contract in `FRAMEWORK.md` 6.8 describes; it also applies to `cancel` and progress events. The heartbeat is not affected, because liveness is judged by bytes heard (the large message itself is evidence of life). **Not measured:** a `ping`'s own round trip. A ping goes through the same queue and the same stream, so I expect the same delay, but I did not measure it separately.

### G. Plateau: the bursts repeated twice more

| | Master RSS | Master private | Master usage(true) | Worker RSS |
|---|---|---|---|---|
| Before the repeats | 78.0 MiB | 36.8 MiB | 26 MiB | 57.3 MiB |
| After repeat 1 | 71.6 MiB | 30.5 MiB | 26 MiB | 57.3 MiB |
| After repeat 2 | 71.8 MiB | 30.6 MiB | 26 MiB | 57.3 MiB |

Growth from repeat 1 to repeat 2: master +156 KiB resident, +696 B `memory_get_usage()`; worker +0. All within tolerance. So the 16 MiB the master holds after the bursts is a level (the allocator's high-water mark for bursts of 1,000 fibers and 7 to 8 MiB messages), not a leak.

### L. Several 4 MiB echoes in flight at once (`--large-concurrency`; the master's `memory_limit` is lifted for this mode only)

| In flight | Payload sum | Wall | Failed | Master PHP peak | Worker PHP peak |
|---|---|---|---|---|---|
| 1 | 4 MiB | 101 ms | 0 | 24 MiB | 20 MiB |
| 2 | 8 MiB | 220 ms | 0 | 30 MiB | 28 MiB |
| 4 | 16 MiB | 372 ms | 0 | 40 MiB | 28 MiB |
| 8 | 32 MiB | 735 ms | 0 | 56 MiB | 24 MiB |
| 16 | 64 MiB | 1,464 ms | 0 | 88 MiB | 28 MiB |

The master's memory grows with the number of large calls in flight (about 4 MiB per call, linearly); the worker's stays flat because it takes one line at a time. **Nothing limits the bytes.** Every bound in the RPC layer (64 in flight, 1,024 waiting, 256 outbound messages, 256 inbound) counts messages, not bytes. At the defaults, 64 calls of 8 MiB each would hold about 512 MiB, and the master's `memory_limit` would end the process long before. See finding F48.

**After the byte budget (P8.3, 2026-12-02, the default `outboundBytes` of 16 MiB):** same mode, same machine.

| In flight | Payload sum | Master PHP peak before | Master PHP peak after |
|---|---|---|---|
| 1 | 4 MiB | 24 MiB | 24 MiB |
| 2 | 8 MiB | 30 MiB | 24 MiB |
| 4 | 16 MiB | 40 MiB | 34 MiB |
| 8 | 32 MiB | 56 MiB | 44 MiB |
| 16 | 64 MiB | 88 MiB | 44 MiB |

The master now levels off at 44 MiB, whatever the number of large calls: the queue holds at most 16 MiB plus one line, and the other senders wait before they encode. The test `BlobTest` checks the same thing at a smaller scale (16 calls of 2 MiB: 37 to 39 MiB of peak growth without a budget, 14.5 MiB with one of 4 MiB, three runs).

**Blobs (P8.3):** a 64 MiB `Blob` sent to a worker: the master's PHP peak grew 3.16 MiB, the worker's 2.04 MiB (64 reads of 1 MiB), the same in three runs. As a message it could not be sent at all (the 8 MiB line limit); an 8 MiB message costs about 48 MiB (F49).

### E. Read chunk size (both ends in one process, 4 MiB echo, median of 15)

| Chunk | 4 KiB | 16 KiB | **64 KiB (default)** | 256 KiB | 1 MiB |
|---|---|---|---|---|---|
| Median ms | 123.2 | 104.0 | **94.4** | 107.0 | 106.3 |

64 KiB was the fastest; the differences from 16 KiB upward are small (about 10%) and within the noise of this machine. 4 KiB is clearly slower. No reason to change it.

### F. Worker start-up and restart

| | Median | Max |
|---|---|---|
| Cold start (`start()` to ready), 10 starts | 130 ms | 143 ms |
| Restart after SIGKILL with no wait, first crash, 5 starts | 147 ms | 159 ms |
| Restart after SIGKILL with the default 0.1 s wait, first crash, 5 starts | 299 ms | 339 ms |

Starting a worker takes about 130 ms on this machine, so the default first wait of 0.1 s roughly doubles the time to recover from a first crash.

## The master's baseline (R20)

| | Value |
|---|---|
| Master at boot (one worker, nothing called yet) | RSS 55.9 MiB, of which about 15.5 MiB private; `memory_get_usage()` 1.2 MiB |
| Master after all phases (the soak, the bursts, the large messages) | RSS 71.8 MiB, `memory_get_usage()` 2.2 MiB; peak RSS 118.4 MiB, reached while an 8 MiB message was passing |
| A worker, boot and end | RSS 55.7 and 57.3 MiB, private 14.8 and 16.4 MiB |

Most of a process's 56 MiB is not its own: a bare `php -r` already shows 52 MiB resident, of which only about 13 MiB is private (the rest is shared libraries and opcache, shared between processes). Eight workers therefore cost about 8 x 15 MiB of private memory, not 8 x 56 MiB.

**The budget and tolerance that later steps are held to (my proposal; you decide):**

1. **Steady-state growth:** at most 4 MiB resident and 256 KiB `memory_get_usage()` per 45,000 calls (or events) after warm-up, on each side. The headless master measured +144 KiB and +7 KiB.
2. **Plateau:** after a burst, repeating the same burst must not raise resident memory by more than the same 4 MiB (check G).
3. **Idle baseline:** the headless master's private memory at boot is about 15.5 MiB. Later phases may add the GUI's share, and P4.8 must record the master's baseline and growth under UI events and hold it to rules 1 and 2. That UI workload is not measured here.

## The UI soak (P4.8, R20)

`php tools/bench/ui-soak.php` (2026-12-01, release shim, headless backend, one worker): the real `Application` with a screen whose list grows from 10 to 40 labels and back every 3 ms (labels created, destroyed and changed, every render diffed) and a worker streaming a progress report every 2 ms. An event is a render or a progress report; the measured part starts after a warm-up of 5,000 events.

| | Value |
|---|---|
| Events measured | 45,004 (50,018 renders and 30,421 progress reports in all, 66 s) |
| Master at boot with the UI | RSS 65.2 MiB, of which 17.4 MiB private; `memory_get_usage()` 1.44 MiB |
| Growth over the measured part | **RSS +8 KiB, private +8 KiB, `memory_get_usage()` -6 KB** (tolerance 4 MiB and 256 KiB): **pass** |

The UI costs the master about 9 MiB of resident memory and 2 MiB of private memory more than the headless master of P2.13 (55.9 and 15.5 MiB): the shim, its fonts and the window's picture. Under the workload it does not grow. A smoke test (`UiSoakScriptTest`, 1,500 events with the test build) keeps the script working.

## The web layer soak (Checkpoint 9)

`php tools/bench/http-soak.php --web` against `php tools/bench/http-soak.php` (2026-12-03, one after the other, the
same machine and load: 5,000 warm-up and 45,000 measured requests at 100 concurrent from a separate PHP process, half
`GET /hello`, half `POST /echo`). With `--web`, every request passes `RequestTracing` (a span line formatted and
written to /dev/null), `Sessions` and `CsrfProtection`; every `GET` comes from a new browser, so it starts a session
and takes a CSRF token, and the store (at most 2,000 sessions) is full before the measured part and then drops its
oldest.

| | Bare server | Web layer |
|---|---|---|
| Failures | 0 | 0 |
| Requests per second (measured part) | 772 | 698 |
| p50 / p99 | 116 / 310 ms | 138 / 306 ms |
| Server after the warm-up: RSS, private, `memory_get_usage()` | 61.5 MiB, 18.2 MiB, 1.7 MiB | 64.0 MiB, 20.2 MiB, 3.0 MiB |
| Growth over the measured part | **RSS +420 KiB, `memory_get_usage()` +26 KiB**: pass | **RSS +468 KiB, `memory_get_usage()` +10 KiB**: pass |

- Memory is flat with the web layer on: 22,500 sessions were started during the measured part and the store stayed
  at its 2,000. The full store holds about 1.3 MiB more than the bare server, about 670 bytes a session; the default
  of 10,000 sessions would be about 6.5 MiB.
- The speeds are the load client's (one PHP process) as much as the server's, on a loaded desktop; the web layer's cost
  per request is within their noise here (P7.2 measured 712 requests/s for the bare server).

## The HTTP server against nginx + PHP-FPM (2026-12-03, F108)

The soak's requests per second (712 to 772 above) were limited by its load client, which is written in PHP. Measured with ApacheBench instead: 20,000 requests of `GET /hello` (17 bytes of JSON), 50 concurrent, keep-alive, after a warm-up of 2,000. Four cores, PHP 8.5.12 with OPcache and no JIT, the `stream_select` loop (no ext-uv).

| Server | PHP processes | Requests/s | p50 | p99 |
|---|---|---|---|---|
| nginx alone, no PHP (the setup's ceiling) | 0 | 8,725 | 4 ms | 33 ms |
| nginx + PHP-FPM | 4 | 3,495 | 13 ms | 34 ms |
| Raphp `HttpServer`, no middleware | 1 | 2,514 | 18 ms | 51 ms |
| nginx + PHP-FPM | 1 | 2,283 | 18 ms | 57 ms |

Over 30,000 requests the server used 86 % of one core: **417 µs of CPU per request**, so one process tops out near 2,400 requests/s. No request failed. The scripts were throwaway; a repeatable benchmark is part of the headless work (PROGRESS 3be).

## The HTTP benchmark by layer (plan P10.1, 2026-12-03)

`php tools/bench/http-compare.php` (needs `oha`; nginx and `php-fpm` for the FPM rows). It starts each server, puts the same load on it with oha (50 keep-alive connections), and reads the server's CPU and memory from the system. The servers are `tools/bench/http-target.php` in three modes, each adding one layer, so **the difference between two modes is that layer's cost**:

- **raw:** Revolt and a listening socket; reads a request up to its blank line and answers. The floor of any server on this loop.
- **amp:** plus Amp's HTTP server, configured as Raphp configures it (limits, `TCP_NODELAY`), with a bare handler.
- **raphp:** plus Raphp's `HttpServer`: its router and error boundary, no other middleware.
- **fpm1, fpm4:** nginx (one worker) in front of PHP-FPM with 1 or 4 PHP processes, the usual PHP setup.

Endpoints: `hello` (17 bytes of JSON), `wait` (the same after 50 ms, the loop free meanwhile; `usleep` in FPM), `cpu` (2,000 chained SHA-256 hashes). Each row is the **median of three 10 s runs** after a 5 s warm-up; spread is (fastest − slowest) ÷ median. CPU per request counts the server's PHP processes only (FPM's master and children; not nginx). Four cores, PHP 8.5.12, OPcache on, no JIT, the `stream_select` loop. The raw results are in `docs/bench/http-compare-2026-12-03.json`.

| Server | Endpoint | Requests/s | Spread | p50 ms | p99 ms | CPU µs per request | RSS MiB | KiB per idle connection |
|---|---|---|---|---|---|---|---|---|
| raw | hello | 33,627 | 48 % | 1.23 | 6.22 | 20.1 | 61.8 | 6.5 |
| raw | wait | 981 | 0 % | 50.57 | 53.98 | 132.5 | 62.2 | 6.5 |
| raw | cpu | 548 | 14 % | 84.42 | 187.35 | 1,788.8 | 62.1 | 6.5 |
| amp | hello | 3,966 | 17 % | 10.42 | 28.71 | 227.1 | 79.6 | 27.8 |
| amp | wait | 969 | 1 % | 50.75 | 60.56 | 462.4 | 80.0 | 27.8 |
| amp | cpu | 452 | 4 % | 109.79 | 151.77 | 2,156.1 | 79.9 | 27.8 |
| raphp | hello | 4,196 | 38 % | 10.41 | 29.72 | 215.1 | 79.7 | 28.1 |
| raphp | wait | 977 | 0 % | 50.68 | 58.60 | 350.8 | 80.1 | 28.1 |
| raphp | cpu | 477 | 5 % | 99.13 | 159.69 | 2,040.2 | 80.0 | 28.1 |
| fpm1 | hello | 5,608 | 28 % | 8.14 | 24.98 | 138.7 | 71.3 | – |
| fpm1 | wait | 15 | 1 % | 2,535.65 | 4,970.31 | 540.5 | 71.9 | – |
| fpm1 | cpu | 433 | 10 % | 103.32 | 170.57 | 2,162.2 | 72.2 | – |
| fpm4 | hello | 6,714 | 27 % | 6.32 | 17.90 | 200.2 | 136.2 | – |
| fpm4 | wait | 74 | 1 % | 648.47 | 1,146.08 | 392.4 | 138.2 | – |
| fpm4 | cpu | 799 | 8 % | 59.39 | 86.67 | 3,638.4 | 139.1 | – |

**The profile by layer (hello, CPU per request):**

| Layer | Cost | Share of Raphp's 215 µs |
|---|---|---|
| The loop and a socket (raw) | 20 µs | 9 % |
| Amp's HTTP server (amp − raw) | about 207 µs | about 96 % |
| Raphp's router and error boundary (raphp − amp) | none measurable (−12 µs, inside the noise) | – |

What it says:

- **Amp's HTTP layer is nearly all of the cost** of a small request. Replacing it (P10.4) is where the 100 µs target is won or lost. The raw server shows the floor is about a tenth of that.
- **Memory per idle connection:** 28 KiB with Amp's server, 6.5 KiB on the bare loop.
- **Waiting:** a 50 ms wait costs a Raphp process nothing but the wait: 977 requests/s from one process, against 15 from one FPM process and 74 from four.
- **CPU-heavy requests** run at the speed of PHP itself in every setup (about 2 ms of hashing each); four FPM processes use four cores, one Raphp process one. Several server processes per port is P10.5.
- **Spread:** the `wait` and `cpu` rows are within the plan's 10 % (except raw cpu, 14 %). The `hello` rows are not (17 to 48 %): this machine was also running a desktop and browsers (load about 4 on 4 cores), and the fastest server is the most disturbed. F110.
- F108's ApacheBench figures (2,514 requests/s for Raphp, 417 µs) were measured with ab sharing the same cores; with oha and this method the same server shows 4,196 and 215 µs. Later steps compare against **this** table, run the same way.

A function-level profile inside Amp's layer needs a profiler extension (excimer or SPX), which this PHP lacks; installing one needs your word. The layer split is enough to choose what to replace first.

## Raphp's own HTTP/1.1 core against Amp's server (plan P10.4, 2026-12-04)

`php tools/bench/http-compare.php --servers=amp,raphp --endpoints=hello,wait,cpu` on the same machine, in one session, on mains power, load about 1.4; median of three 10 s runs after a 5 s warm-up, 50 connections. Raw JSON: `docs/bench/http-compare-2026-12-04-p10.4.json`.

| server | path | req/s | spread | p50 ms | p99 ms | CPU µs/req | RSS MiB | KiB per idle connection |
|---|---|---|---|---|---|---|---|---|
| amp | hello | 4,057 | 14 % | 9.75 | 30.25 | 222.5 | 81.5 | 29.4 |
| amp | wait | 952 | 0 % | 51.43 | 62.35 | 606.8 | 81.8 | 29.4 |
| amp | cpu | 460 | 18 % | 98.96 | 148.49 | 2,097.7 | 81.8 | 29.4 |
| raphp | hello | **7,841** | 27 % | **5.94** | **14.05** | **118.3** | 74.5 | **22.1** |
| raphp | wait | 977 | 0 % | 50.70 | 57.74 | **230.3** | 74.7 | 22.1 |
| raphp | cpu | 520 | 2 % | 86.65 | 200.73 | 1,874.6 | 74.9 | 22.1 |

Against the P10.1 baseline (Raphp on Amp's server: hello 4,196 req/s at 215 µs), the small request costs **45 % less CPU and is served 1.9 times as fast**. The plan's aim was 100 µs; 118 µs is where it stands. Where the time went, measured by timing the phases of a request under the same load (no profiler is installed here): before tuning, building the request took 39 µs (26 of them league/uri parsing a whole URL), writing the answer 32, parsing 17, the router and middleware 11, and about 60 µs went to the read path (two timeout timers per request, subscriptions, fiber switches). After it: a light PSR-7 URI built from the parsed parts, headers the parser has checked set without a second check, and one deadline timer per connection, set again only when it fires early. What is left is mostly the event loop: without ext-uv, ev or event, Revolt's `stream_select()` rebuilds its list of every watched socket at each turn (50 here), for Amp's server as for Raphp's. A loop extension would be the next step for both (an install: your word).

The soaks (`tools/bench/http-soak.php`, 45,000 requests each after 5,000 of warm-up) pass on the new core: bare 669 requests/s, no failure, resident growth 40 KiB; `--web` (tracing, sessions, CSRF) 583 requests/s, no failure, resident growth 344 KiB; both within the tolerance.

## Several HTTP processes on one port (plan P10.5, 2026-12-04)

`php tools/bench/http-scale.php`: the same small app (`tools/bench/http-scale-app.php`, a 17-byte JSON answer) on 1, 2 and 4 HTTP processes, oha with 50 keep-alive connections for 10 s after a 3 s warm-up, the CPU of all the processes together from /proc. Four cores, shared with oha; the desktop busy (load about 2 to 3), so the runs move.

| processes | `SO_REUSEPORT` req/s | CPU µs/req | p99 ms | inherited listener req/s | CPU µs/req | p99 ms |
|---|---|---|---|---|---|---|
| 1 | 8,589 | 108 | 11.3 | 6,551 | 135 | 37.0 |
| 2 | 12,410 | 139 | 13.5 | 15,009 | 121 | 11.1 |
| 4 | 18,271 | 143 | 11.8 | 18,298 | 138 | 10.8 |

Throughput grows with the processes, 2.1 times at four, both ways; the limit at four is the cores the load tool shares. An earlier run gave 7,575, 8,482 and 14,301: the machine was busier. The relay (D96), one call at a time to a compute worker that echoes: 194 to 362 µs from the master, 519 to 755 µs from an HTTP process through the master (150 to 440 µs more, over three runs).

## Checkpoint 10: Raphp's own server against the baseline and nginx + PHP-FPM (2026-12-05)

`php tools/bench/http-compare.php --servers=raw,amp,raphp,fpm1,fpm4 --endpoints=hello,wait,cpu`, the same machine and method as P10.1: median of three 10 s runs after a 5 s warm-up, 50 keep-alive connections, oha 1.17.0, PHP 8.5.12 with OPcache and no JIT, the `stream_select` loop. On mains power; the load was 1.3 at the start and 6.6 at the end. Raw JSON: `docs/bench/http-compare-2026-12-05-checkpoint10.json`.

| server | path | req/s | spread | p50 ms | p99 ms | CPU µs/req | RSS MiB | KiB per idle connection |
|---|---|---|---|---|---|---|---|---|
| raw | hello | 67,480 | 11 % | 0.73 | 1.66 | 11.3 | 62.1 | 6.5 |
| raw | wait | 973 | 0 % | 51.11 | 54.41 | 327.6 | 62.6 | 6.5 |
| raw | cpu | 625 | 1 % | 77.22 | 155.99 | 1,582.5 | 62.4 | 6.5 |
| amp | hello | 5,818 | 2 % | 8.82 | 13.90 | 156.5 | 79.7 | 27.6 |
| amp | wait | 976 | 0 % | 50.65 | 58.36 | 464.0 | 80.1 | 27.6 |
| amp | cpu | 535 | 2 % | 91.34 | 135.89 | 1,842.2 | 80.1 | 27.6 |
| raphp | hello | **9,046** | 5 % | **5.65** | **7.54** | **103.3** | 74.4 | 22.4 |
| raphp | wait | 974 | 1 % | 50.83 | 58.66 | 390.1 | 74.5 | 22.4 |
| raphp | cpu | 574 | 0 % | 84.60 | 146.56 | 1,723.2 | 74.8 | 22.4 |
| fpm1 | hello | 6,130 | 62 % | 7.66 | 18.89 | 129.6 | 71.1 | – |
| fpm1 | wait | 15 | 1 % | 2,562.10 | 4,991.92 | 884.4 | 71.6 | – |
| fpm1 | cpu | 520 | 1 % | 94.68 | 109.01 | 1,850.9 | 72.0 | – |
| fpm4 | hello | 7,908 | 10 % | 5.23 | 16.23 | 175.9 | 137.0 | – |
| fpm4 | wait | 74 | 0 % | 657.55 | 1,155.83 | 691.1 | 139.0 | – |
| fpm4 | cpu | 636 | 50 % | 76.40 | 118.00 | 3,290.3 | 139.6 | – |

Against the P10.1 baseline (Raphp on Amp's server, hello: 4,196 requests/s, 215 µs, p99 29.7 ms, 28.1 KiB per idle connection), one Raphp process now serves **9,046 requests/s at 103 µs**, p99 7.5 ms, 22.4 KiB per idle connection: 2.2 times as fast at half the CPU. Amp's server was faster in this run too (5,818 against 3,966: a quieter machine), so the fairer figure is the one measured side by side: **1.55 times Amp's server**. P10.4's aim was 100 µs.

Against nginx + PHP-FPM: one Raphp process answers more small requests than four FPM processes (9,046 against 7,908), with a third of the p99; a request that waits 50 ms costs it nothing but the wait (974 requests/s, against 15 and 74); CPU-heavy requests run at PHP's speed, and four FPM processes use four cores where one Raphp process uses one (several processes per port: [P10.5](#several-http-processes-on-one-port-plan-p105-2026-12-04)).

The `wait` rows cost more CPU than at P10.4 (Raphp 390 against 230 µs), and the bare loop moved the same way (328 against 133 µs): the machine, not Raphp. The spread of the FPM `hello` and `cpu` rows (50 to 62 %) is the load rising during their runs.

**The soaks**, the same day: `http-soak.php` (5,000 warm-up and 45,000 measured requests at 100 concurrent): bare 7,301 requests/s, `--web` 5,031, no failure in either; resident growth 72 KiB each, `memory_get_usage()` +10.4 and +10.6 KiB, against 4 MiB and 256 KiB: pass. (Checkpoint 9's 772 and 698 were its PHP load client's limit, F108.) The UI soak (`ui-soak.php`, headless shim): resident +4 KiB, `memory_get_usage()` −1.9 KiB: pass. h2spec over TLS: every case passed (`H2specTest`). The smuggling suite (the HTTP/1.1 parser's 43 tests) passes, and the parser fuzzer ran 200,000 inputs in 3.3 s with no failure.

## The read-only benchmark: PostgreSQL rows as JSON (plan P11.3, 2026-12-05)

`php tools/bench/http-compare.php --servers=raphp,fpm1,fpm4 --endpoints=hello,wait,db`, the method of Checkpoint 10:

- the median of three 10 s runs after a 5 s warm-up;
- 50 keep-alive connections, oha 1.17.0;
- PHP 8.5.12 with OPcache and no JIT, the `stream_select` loop;
- four cores, on mains power.

The load average was 2.1 at the start and 7.2 at the end (a desktop session with a browser and a video player). Raw JSON: `docs/bench/http-compare-2026-12-05-p11.3.json`.

**What `db` does.** `GET /db` runs `SELECT id, name, price FROM items WHERE id > ? ORDER BY id LIMIT 20` from a random place in a 1,000-row table and answers the rows as JSON (about 900 bytes).

- **The database.** The harness starts a private PostgreSQL 18.3 for it (a Unix socket, durability off) and seeds the table.
- **Raphp** runs one HTTP process and four database workers (`Raphp\Database`, `--db-workers=4`).
- **PHP-FPM** runs the same query with PDO from each PHP process, over a **persistent** connection. That is FPM's best case: a new connection per request would cost it more.
- **PostgreSQL's own CPU** is counted for neither side.

| server | path | req/s | spread | p50 ms | p99 ms | CPU µs/req | RSS MiB |
|---|---|---|---|---|---|---|---|
| raphp | hello | 8,502 | 7 % | 5.62 | 12.44 | 109.7 | 302.1 |
| raphp | wait | 974 | 1 % | 50.85 | 54.99 | 407.5 | 302.5 |
| raphp | **db** | **2,778** | 4 % | 17.61 | **30.98** | 653.0 | 303.7 |
| fpm1 | hello | 6,350 | 11 % | 7.34 | 17.82 | 128.6 | 71.3 |
| fpm1 | wait | 15 | 0 % | 2,553.95 | 4,956.82 | 952.4 | 71.8 |
| fpm1 | db | 1,678 | 11 % | 28.49 | 51.39 | 289.0 | 73.1 |
| fpm4 | hello | 4,043 | 4 % | 12.10 | 21.33 | 291.0 | 136.6 |
| fpm4 | wait | 74 | 0 % | 638.46 | 1,151.40 | 733.7 | 138.5 |
| fpm4 | **db** | **2,723** | 43 % | 14.33 | 42.79 | **402.3** | 141.7 |

- **Throughput.** One Raphp process with four database workers served as many database requests as four FPM processes: 2,778 against 2,723 requests/s. Its p99 was lower (31 against 43 ms), and it served 1.7 times what one FPM process did.
- **CPU.** Raphp used more CPU per database request: 653 µs, against 402 µs for four FPM processes and 289 µs for one (F135).
- **Memory.** The RSS column does not compare fairly. Raphp's rows include its four database workers, which ran for every endpoint. RSS also counts shared pages once in each process (F50).
- **Noise.** The machine was busier than at Checkpoint 10: `fpm4 hello` gave 4,043 requests/s here against 7,908 then. The 43 % spread of `fpm4 db` is the load rising during its runs. Compare the rows of this table with each other, not with earlier tables.

**Where Raphp's CPU goes (F135).** Measured separately, with the same query and 50 requests in flight:

- **The master spent about 500 µs per database request.**
  - About 100 µs is the HTTP request itself (`hello`).
  - 60 to 130 µs is the call to a worker with its 20 rows (`Supervisor::call()`, measured without HTTP).
  - The rest is what any request that waits costs on the `stream_select` loop. Compare `wait` (407 µs) with `hello` (110 µs); the bare loop showed the same gap at Checkpoint 10.
- **The database workers spent 300 to 400 µs per request**: PDO, and encoding the answer.

At about 500 µs a request, one master process tops out near 2,000 to 2,800 requests/s. Here the master's core is the limit, not the workers. Two ways to lower it, neither tried yet:

- **A loop driver that costs less per wake-up**: `ext-ev` or `ext-uv`, which Revolt uses when present. Installing one needs your word.
- **Several HTTP processes on one port** (P10.5), to use the other cores.

## Findings

- **F48 (measured, P2.13): the queues are bounded by message count, not bytes.** Several large calls in flight make the master's memory grow linearly with their number, with no limit but PHP's `memory_limit`. The cap on a single message (8 MiB) is the only byte limit. I have **not** changed anything. A byte budget for the outbound queue (and for the bytes of calls in flight) is the obvious fix; it is a design change to decide, not a tuning. It is recorded as risk R26. **Addressed at P8.3 (D84, proposed):** see the table after section L.
- **F49 (measured, P2.13): a message needs about 6 times its size in PHP memory.** With the default `memory_limit` of 128M an 8 MiB message is safe (about 48 MiB), but a worker or master with a limit of 64M or less could die on a message near the cap. The limit of 8 MiB was chosen without this measurement. **P8.3:** payloads too large to carry as messages go as blobs (FRAMEWORK 6.9), which cost a chunk, not 6 times the payload.
- **F50 (measured, P2.13): the recycling threshold reads `VmRSS`, which includes shared pages.** A fresh PHP process shows 52 to 56 MiB resident but only 13 to 16 MiB private. `RecyclePolicy::maxMemoryBytes` compares against `VmRSS` (D41), so a threshold has to be set above that baseline, and the share of other workers' pages is counted in each worker. `RssAnon` (private resident memory) measures a worker's own growth better. I have **not** changed `ProcessMemory`; it is a one-line change in tested code, to decide.

## Checking my unmeasured numbers

| Number | Measured | Verdict |
|---|---|---|
| In-flight cap 64 | Throughput rises until 64 to 256 in flight and then stops; 64 keeps p50 at 2.6 ms | Keep |
| Waiting list 1,024 | 1,000 waiting calls work; p99 rises to 164 ms, throughput drops about a third from the peak | Keep; no evidence either way for another value |
| Outbound buffer 256, inbound 256 | Never reached in these workloads | Unchanged, not shown to be right or wrong; see F48 for what they do not bound |
| 64 KiB read chunk | Fastest of five sizes, within noise from 16 KiB up | Keep |
| 8 MiB line limit | Works up to 8 MiB minus 4 KiB; 9 MiB refused cleanly; costs about 48 MiB of PHP memory and 0.2 s of head-of-line delay at the limit | Keep, with F49 noted |
| Handshake timeout 5 s (10 s for supervised workers) | A worker is ready in 130 to 170 ms | About 30 to 70 times the need, generous |
| Ready timeout 5 s | A restart takes 0.15 to 0.34 s | Generous |
| Restart wait 0.1 s doubling to 10 s, 5 crashes in 60 s | Process start is 130 ms | The first wait roughly equals the start time; the rest is a policy choice, not something to measure |
| Heartbeat 2 s, three misses | Not measured here (behaviour is covered by tests) | Unchanged |

## Filesystem: how long the loop stalls during a large file (P2B.1)

`php tools/bench/filesystem.php` (default 32 MiB; a timer that should tick every millisecond records the longest gap between ticks). Same machine and load as above. Hot cache means the file was just written; "cold" drops the file from the page cache with `dd iflag=nocache` (it has no effect on tmpfs, so only the btrfs cold rows are really cold).

| 32 MiB file, longest stall of the loop | tmpfs, hot | btrfs, hot | btrfs, cold |
|---|---|---|---|
| `openRead()`, slice 0 (a turn after every chunk) | 2.6 ms | 1.2 ms | 3.5 ms |
| `openRead()`, slice 0.5 ms | 1.2 ms | 1.2 ms | 5.0 ms |
| **`openRead()`, slice 2 ms (the default)** | **2.2 ms** | **2.3 ms** | **7.2 ms** |
| `openRead()`, slice 10 ms | 10.2 ms | 10.2 ms | 14.9 ms |
| `openRead()`, slice 50 ms | 18.7 ms | 35.6 ms | 50.3 ms |
| `read()` (the whole file as a string) | 57.5 ms | 89.5 ms | 52.8 ms |
| `file_get_contents()` (the built-in) | 34.8 ms | 37.8 ms | 97.4 ms |
| `fread()` loop without yielding | 16.6 ms | 34.2 ms | 82.2 ms |

Total time for the same rows (hot tmpfs): `openRead()` at the default slice 17.7 ms, `read()` 121.9 ms, `file_get_contents()` 34.7 ms.

- **The stall is about one slice** (the slice plus a chunk's own time), and a slice of 2 ms costs no speed against 10 or 50 ms; a slice of 0 is slower (28 ms against 18 ms for 32 MiB). So 2 ms stays. A cold disk adds the time of one chunk read, which is where the cooperative approach helps most: the built-in read stalled the loop for 97 ms on the cold file, the stream for 7 ms.
- **`read()` is not a good way to read a large file.** Putting the chunks together into one string is a single copy plus fresh memory pages that cannot be spread over turns of the loop: it took 120 to 230 ms for 32 MiB (three to six times the built-in) and still stalled the loop for 50 to 90 ms at the end, as long as or longer than the built-in's own stall. The chunk size makes no difference (65,536 bytes to 32 MiB: 99 to 113 ms). It needs twice the file's size in memory (a 64 MiB file ran out of the 128M `memory_limit`). It is fine for small files; large ones belong to `openRead()`. This is why `Filesystem::read()` says so in its documentation (F52).
- A single `fread()` of one chunk can still block as long as the disk takes to return it. A slow or remote disk stalls the loop for that long.

## Line splitting (P2B.3: `php tools/bench/lines.php`)

| | `LineBuffer` | Amp `splitLines()` |
|---|---|---|
| 16 MB without a newline, 4 KiB chunks | **46 ms** | **2,926 ms** (about 64 times slower) |
| Ordinary text: 195,000 lines in 64 KiB chunks | 34.5 ms | 41.5 ms |

Amp's splitter explodes the whole buffer again for every chunk, so a long line costs time in proportion to its square, and it has no limit on the length of a line. `LineBuffer` scans each chunk once and refuses a line over its limit (F54). On ordinary text the two are equal. The first version of `LineBuffer` (a loop of `strpos`) was 1.6 times slower than Amp on ordinary text (55 ms against 34 ms); switching to `explode()` fixed that.

## How much to trust this

- **One machine, a loaded desktop.** Two full runs (the first before G and L were added) gave speeds that differ by up to 30% (the soak: 4,808 and 5,918 calls/s; 64 in flight: 24,145 and 17,511 calls/s), while the steady-state memory numbers agreed within 0.3 MiB (the burst peaks within 2 to 4 MiB). Use the speeds as a rough scale only.
- **One worker, one master, one stream.** Pools, several streams and a worker making calls back to the master are not measured.
- **The payload is a long string of one letter.** Real data with escapes or deep structure costs more to encode and decode.
- **A synthetic workload.** There are no UI events, no real handlers, no disk or network. P4.8 measures the UI-event workload.
- **The soak is 50,000 calls plus about 150,000 more in the other phases**, which satisfies the plan's 10,000, but it is minutes, not days.
