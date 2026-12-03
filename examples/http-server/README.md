# http-server

A small web application on Raphp's runtime (plan P7.5): a JSON API, a page with its script and style, and a WebSocket feed. The heavy work, counting primes, runs in worker processes, so the server keeps answering while it runs.

```sh
php examples/http-server/main.php                     # http://127.0.0.1:8080
php examples/http-server/main.php --allow-crash       # also POST /api/crash, to see a worker crash and come back
php examples/http-server/main.php --self-check        # call itself over loopback, print a JSON report, exit 0 or 1
php examples/http-server/main.php --tls               # https://127.0.0.1:8080, a self-signed certificate made at start
php examples/http-server/main.php --tls-cert=cert.pem --tls-key=key.pem   # HTTPS with your own certificate
```

Options: `--listen=HOST:PORT` (loopback by default; port 0 picks a free one), `--workers=1..8` (default 2), `--tls` or `--tls-cert` with `--tls-key` (plan P8.1). The self-signed certificate of `--tls` names localhost, 127.0.0.1 and ::1, lives in a private temporary directory removed at the end, and makes a browser warn; `--self-check --tls` runs every check over HTTPS and `wss://`, trusting that certificate. Ctrl-C stops it in order: no new connections, requests in flight answered, feed connections closed with 1001, then the workers. Exit code 130.

## What it serves

| Route | What |
|---|---|
| `GET /` | the page (`public/index.html`) |
| `GET /static/{name}` | `app.js`, `style.css` |
| `GET /api/health` | `{"ok": true, "stats": {...}}` |
| `POST /api/primes` | `{"limit": N}` (2 to 20,000,000) gives `{"limit", "primes", "largest", "milliseconds", "pid"}`; counted in a worker |
| `POST /api/crash` | only with `--allow-crash`: a worker kills itself during the request; the answer is 503 and the next request works |
| `GET /feed` | WebSocket: `hello`, then `job` for each finished job and `stats` every second |

Errors are JSON: 400 for a body that is not `{"limit": N}`, 422 for a limit out of range, 503 when the worker crashed during the request (it is restarted by itself), 504 when it took longer than 30 s.

## How it is built

- `main.php` is both roles: the master (server, supervisor) and, started again with `--role=worker`, the worker (`worker.php`, `src/PrimesService.php`).
- `src/Api.php` checks the input and calls the worker through the supervisor; worker failures become HTTP statuses.
- `src/StaticFiles.php` reads `public/` once at start and answers from memory, with an ETag.
- `src/Feed.php` sends through a `Broadcaster` with a 256 KiB budget per page, so a page that stops reading is dropped, not hoarded for.
- The sieve in the worker yields to its event loop after each prime's pass, so the worker keeps answering the master's heartbeat during long counts.
- `src/SelfCheck.php` is the `--self-check`: the pages, the API, the feed, a 10,000,000 count with a health request answered meanwhile, bad input, a worker crash during a request, and the next request answered by the new worker.

## As one binary

```sh
RAPHP_PHP_BUILD_DIR=/the/php/build RAPHP_EMBED_SHIM=none bash build/raphp-build.sh --app=examples/http-server --out=/an/exec/dir
/an/exec/dir/http-server --self-check
```

No shim is needed (no window). The PHP build must have `ext-filter` and `ext-ctype` (the HTTP client's packages need them, F84); the build command checks and stops otherwise.
