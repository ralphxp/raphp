# web-app

A small site on Raphp's web layer (plan P9.8): sign up, log in, write notes, share a note with a link that expires,
and read your notes from a script with an API token. Every request has a trace id, in its response and in every log
line it causes, the password worker's included. It is laid out as an application made from the project template
(`project/web`, D99, D101): no entry script, run by the `raphp` command.

```sh
bin/raphp serve --app=examples/web-app                       # http://127.0.0.1:8080 (APP_LISTEN to change it)
bin/raphp serve --app=examples/web-app --listen=HOST:PORT    # port 0 picks a free one
bin/raphp self-check --app=examples/web-app                  # use the site over loopback, print a JSON report, exit 0 or 1
```

(From inside `examples/web-app`, `../../bin/raphp serve` finds the application by its folder.)

Signed links need a key. Give one in `APP_KEY` (32 bytes in base64url):

```sh
export APP_KEY=$(php -r 'echo sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);')
```

Without it, a key is made at start (a notice says so) and links stop working when the program ends. A key that is
given but is not 32 bytes in base64url stops the start with `raphp: Invalid configuration (APP_KEY)`, before anything
listens. Users and notes live in memory, so a restart forgets them too. Ctrl-C stops the server, then the workers; exit code 130.

## What it serves

| Route | What | Shows |
|---|---|---|
| `GET /` | home | the session, the trace id (`X-Request-Id`) |
| `GET`, `POST /signup` | sign up: name, e-mail address, password | validation (422 with every error, values kept), CSRF, the password hashed in a worker, login with a new session id |
| `GET`, `POST /login` | log in, back to the page asked for | `Authenticator::attempt()`, the same answer for an unknown address and a wrong password, throttling (429), `localPath()` |
| `POST /logout` | log out | the session ended |
| `GET`, `POST /notes` | your notes, a form to add one | a guarded page (303 to `/login?next=...`), a message kept in the session and shown once, escaped output |
| `GET /shared/{id}` | a note, for anyone with the link | a signed URL valid for an hour; changed or expired, 403 |
| `GET /account`, `POST /account/token` | make an API token, shown once | only its hash is kept |
| `GET /api/notes` | your notes as JSON | `Authorization: Bearer <token>`; 401 without; no CSRF check for a token without cookies |

## How it is built

- `bootstrap/app.php` is the application: the password workers (a `SodiumPasswordHasher`, pool of two), the
  services (the server's limits, the URL signer made from `APP_KEY`), and the `self-check` command. The `raphp`
  command loads it in the master and again in each worker, which it starts as itself with `--role=worker`.
- `config/app.php` reads `APP_KEY` and `APP_LISTEN` from the environment (or a `.env` beside it).
- `routes/web.php` builds the site from the container's parts and hands it the `Routes`.
- `src/Site.php` has the middleware (`RequestTracing`, `Sessions`, `CsrfProtection`, in that order) and the routes,
  the API's in a group (`/api`, names `api.`).
- `src/Users.php` is the site's `TokenUserProvider`: the site owns its users. `src/Notes.php` keeps the notes.
- `src/Page.php` is the HTML: one layout, and form pieces that escape what they print.
- `src/SelfCheck.php` is the `self-check` command: it keeps the session cookie and posts each form with its CSRF token,
  as a browser does, then uses the API as a script does.

## As one binary

```sh
RAPHP_PHP_BUILD_DIR=/the/php/build RAPHP_EMBED_SHIM=none bash build/raphp-build.sh --app=examples/web-app --out=/an/exec/dir
/an/exec/dir/web-app self-check
/an/exec/dir/web-app                 # no command: serve
```

No shim is needed (no window). The `raphp` launcher is the binary's entry, and the binary starts itself again as its
workers. `--layout=phar` makes `web-app.phar`, run as `php web-app.phar self-check`.
