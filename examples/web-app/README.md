# web-app

A small site on Raphp's web layer (plan P9.8): sign up, log in, write notes, share a note with a link that expires,
and read your notes from a script with an API token. Every request has a trace id, in its response and in every log
line it causes, the password worker's included.

```sh
php examples/web-app/main.php                       # http://127.0.0.1:8080
php examples/web-app/main.php --listen=HOST:PORT    # port 0 picks a free one
php examples/web-app/main.php --self-check          # use the site over loopback, print a JSON report, exit 0 or 1
```

Signed links need a key. Give one in `APP_KEY` (32 bytes in base64url):

```sh
export APP_KEY=$(php -r 'echo sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);')
```

Without it, a key is made at start (a notice says so) and links stop working when the program ends. Users and notes
live in memory, so a restart forgets them too. Ctrl-C stops the server, then the workers; exit code 130.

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

- `main.php` is both roles: the master (server, supervisor) and, started again with `--role=worker`, the password
  worker (`worker.php`: a `SodiumPasswordHasher`, pool of two).
- `src/Site.php` has the middleware (`RequestTracing`, `Sessions`, `CsrfProtection`, in that order) and the routes.
- `src/Users.php` is the site's `TokenUserProvider`: the site owns its users. `src/Notes.php` keeps the notes.
- `src/Page.php` is the HTML: one layout, and form pieces that escape what they print.
- `src/SelfCheck.php` is the `--self-check`: it keeps the session cookie and posts each form with its CSRF token,
  as a browser does, then uses the API as a script does.

## As one binary

```sh
RAPHP_PHP_BUILD_DIR=/the/php/build RAPHP_EMBED_SHIM=none bash build/raphp-build.sh --app=examples/web-app --out=/an/exec/dir
/an/exec/dir/web-app --self-check
```

No shim is needed (no window). The binary starts itself again as its workers.
