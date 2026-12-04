# Authentication

Log users in with a password, keep them logged in through the session, and guard the pages that need a user. Programs
can use API tokens instead. Your application owns its users; Raphp only asks for them.

## A complete example

One file plays two roles: the server, and a worker process that hashes passwords. Checking a password takes about
0.2 seconds of CPU on purpose, so it never runs in the server's event loop. Save this as `apps/accounts/main.php`:

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Auth\ApiTokens;
use Raphp\Auth\Authenticatable;
use Raphp\Auth\Authenticator;
use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Auth\TokenUserProvider;
use Raphp\Auth\WorkerPasswordHasher;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\CsrfProtection;
use Raphp\Http\FormReader;
use Raphp\Http\HttpServer;
use Raphp\Http\Sessions;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../vendor/autoload.php';

// Worker role: hashes and checks passwords, away from the server's event loop.
if (WorkerArguments::isWorker($argv)) {
    $arguments = WorkerArguments::parse($argv);
    $handlers = new HandlerRegistry();
    (new SodiumPasswordHasher())->register($handlers);

    exit((new WorkerRuntime((new LoggerFactory())->create(LogLevel::Warning)))->run($arguments, $handlers));
}

final readonly class User implements Authenticatable
{
    public function __construct(public string $id, public string $email, public string $hash, public string $tokenHash) {}

    public function authId(): string
    {
        return $this->id;
    }

    public function passwordHash(): ?string
    {
        return $this->hash;
    }
}

/** The application's users: here in memory; usually a database. */
final class Users implements TokenUserProvider
{
    /** @var array<string, User> */
    public array $byId = [];

    public function findById(string $id): ?Authenticatable
    {
        return $this->byId[$id] ?? null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        foreach ($this->byId as $user) {
            if (strcasecmp($user->email, trim($login)) === 0) {
                return $user;
            }
        }

        return null;
    }

    public function findByTokenHash(string $hash): ?Authenticatable
    {
        foreach ($this->byId as $user) {
            if (hash_equals($user->tokenHash, $hash)) {
                return $user;
            }
        }

        return null;
    }
}

// Master role.
$logger = (new LoggerFactory())->create(LogLevel::Warning);
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition('passwords', (new SelfCommand())->resolve(__FILE__), pool: 2));

$users = new Users();
$passwords = new WorkerPasswordHasher($supervisor, 'passwords');
$auth = new Authenticator($users, $passwords);
$forms = new FormReader();

$server = new HttpServer($logger);
$server->addMiddleware(new Sessions());
$server->addMiddleware(new CsrfProtection(
    forms: $forms,
    // programs with a token and no cookie cannot be forged
    exempt: static fn(Request $request): bool => $request->hasHeader('authorization') && !$request->hasHeader('cookie'),
));

$text = static fn(int $status, string $body, array $headers = []): Response
    => new Response($status, ['content-type' => 'text/plain; charset=utf-8', ...$headers], $body . "\n");

$server->route('GET', '/', static fn(Request $request): Response
    => $text(200, 'hello ' . ($auth->user($request)?->authId() ?? 'guest')));

$server->route('GET', '/login', static function (Request $request): Response {
    $next = htmlspecialchars($request->getQueryParameter('next') ?? '/');

    return new Response(200, ['content-type' => 'text/html; charset=utf-8'], '<form method="post" action="/login">'
        . CsrfProtection::field($request)
        . "<input type=\"hidden\" name=\"next\" value=\"{$next}\">"
        . '<input name="email"> <input name="password" type="password"> <button>Log in</button></form>' . "\n");
});

$server->route('POST', '/login', static function (Request $request) use ($auth, $forms, $text): Response {
    $form = $forms->read($request);
    $result = $auth->attempt($request, (string) $form->value('email'), (string) $form->value('password'));
    if ($result->throttled()) {
        return $text(429, 'Too many failed logins. Try again later.', ['retry-after' => (string) $result->retryAfter]);
    }
    if (!$result->succeeded) {
        return $text(401, 'Wrong e-mail address or password.');
    }

    return new Response(303, ['location' => Authenticator::localPath($form->value('next'))]);
});

$server->route('POST', '/logout', static function (Request $request) use ($auth): Response {
    $auth->logout($request);

    return new Response(303, ['location' => '/']);
});

$server->route('GET', '/account', $auth->protect(
    static fn(Request $request): Response => $text(200, 'your account, user ' . $auth->user($request)?->authId()),
    loginPath: '/login',
));
$server->route('GET', '/api/me', $auth->protect(
    static fn(Request $request): Response => new Response(200, ['content-type' => 'application/json'], json_encode(['id' => $auth->user($request)?->authId()]) . "\n"),
));

$server->expose('127.0.0.1:8080');
$kernel = new Kernel($logger);
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $server, $users, $passwords): void {
    $supervisor->start();
    $supervisor->awaitReady('passwords');
    // a demo user; a real application signs users up and stores the hash
    $token = ApiTokens::create();
    $users->byId['7'] = new User('7', 'ada@example.org', $passwords->hash('correct horse'), ApiTokens::hash($token));
    fwrite(STDOUT, "API token of user 7: {$token}\n");
    $server->start();
    $kernel->awaitStop();
}));
```

Run it with `php apps/accounts/main.php`. A walk through it with curl (keeping the cookie, and posting the form's
token with each `POST`) gave:

| Request | Answer |
|---|---|
| `GET /account?tab=2`, not logged in | 303 to `/login?next=%2Faccount%3Ftab%3D2` |
| `POST /login` with a wrong password | 401 `Wrong e-mail address or password.` (0.34 to 0.45 s) |
| `POST /login` with an unknown e-mail address | 401 `Wrong e-mail address or password.` (0.40 to 0.45 s) |
| `POST /login` with the right password and `next=/account?tab=2` | 303 to `/account?tab=2`, and a new session cookie |
| `GET /account?tab=2` | `your account, user 7` |
| `GET /` with the session id from before the login | `hello guest` |
| `GET /api/me` with `Authorization: Bearer <the token printed at start>` | `{"id":"7"}` |
| `GET /api/me` with a wrong token | 401 `Log in first.`, `WWW-Authenticate: Bearer` |
| `POST /login` with `next=//evil.example/` | 303 to `/` |
| The 11th try at one account after 10 wrong passwords | 429, `Retry-After: 897`, answered in 8 ms |

While 20 logins were being checked at once, `GET /` still answered in 4 to 68 ms.

## The pieces

| You provide | Raphp provides |
|---|---|
| A user class that implements `Authenticatable`: `authId()` and `passwordHash()` | `Authenticator`: `attempt()`, `login()`, `logout()`, `user()`, `protect()`, `guard()` |
| A `UserProvider`: `findById()` and `findByLogin()` (and `findByTokenHash()` for tokens) | `WorkerPasswordHasher`, and `SodiumPasswordHasher` for the worker |
| A worker that registers the hasher | `LoginThrottle` and `ApiTokens` |

`authId()` is what the session keeps: a stable id, never reused. The provider's methods may wait on a database; they
run in the server like any handler code.

## Passwords

`SodiumPasswordHasher` makes Argon2id hashes (`$argon2id$v=19$m=65536,t=2,p=1$...`) with a fresh salt each time.
Register it in a worker, and use a `WorkerPasswordHasher` in the server:

```php
// worker
(new SodiumPasswordHasher())->register($handlers);

// server
$supervisor->register(new WorkerDefinition('passwords', (new SelfCommand())->resolve(__FILE__), pool: 2));
$passwords = new WorkerPasswordHasher($supervisor, 'passwords');

$hash = $passwords->hash($form->value('password'));   // at sign-up: store $hash
```

- Each worker checks one password at a time; `pool: 2` checks two at once. Size the pool to the logins you expect
  and the cores you have.
- Passwords are 1 to 4096 bytes. `hash()` throws `InvalidArgumentException` outside that; `verify()` returns false.
- The settings (`new SodiumPasswordHasher($opsLimit, $memLimit)`) live in the worker. The default uses 64 MiB per
  hash. When you raise them, `$passwords->needsRehash($hash)` tells you, after a successful login, to hash the
  password again and store the new hash.

> **Warning:** never call `SodiumPasswordHasher` in the server. Each call stops every request for its whole length.

## Logging in and out

```php
$result = $auth->attempt($request, $email, $password);
$result->succeeded;   // true: logged in
$result->user;        // the Authenticatable, on success
$result->throttled(); // too many failures: answer 429 with Retry-After: $result->retryAfter
```

On success, the session gets a new id: an id someone saw or planted before the login is worth nothing afterwards. The
session also gets a new [CSRF](csrf.md) token, so forms opened before the login must be reloaded.

An unknown e-mail address takes the same path as a wrong password: it is checked against a dummy hash, so the time
and the answer do not tell which accounts exist. Give the same message for both, as the sample does.

`$auth->login($request, $user)` logs a user in without a password: after signing up, or after a check of your own.
`$auth->logout($request)` ends the whole session.

All of these need the [`Sessions`](sessions.md) middleware; without it they throw `LogicException`.

## The current user

```php
$user = $auth->user($request);   // your Authenticatable, or null
```

The user is looked up once per request and kept on the request. A user deleted since the login is null.

## Guarding pages

```php
$server->route('GET', '/account', $auth->protect($handler, loginPath: '/login'));
$server->route('GET', '/api/me', $auth->protect($handler));          // 401 only
$server->addMiddleware($auth->guard('/login'));                       // every route
```

A visitor who is not logged in gets:

- for `GET` and `HEAD` with a `loginPath`: a redirect to it, with the page they wanted in `next`;
- otherwise: 401 `Log in first.` (with `WWW-Authenticate: Bearer` when your provider knows tokens).

After the login, send the visitor on with `Authenticator::localPath($next)`. It returns `$next` only when it is a path
on your site, and `/` otherwise, so the `next` value cannot send anyone to another site.

## Throttling

The `Authenticator` counts failed logins with a `LoginThrottle`:

```php
new Authenticator($users, $passwords, new LoginThrottle(
    perAccount: 10,    // failures for one e-mail address, from any address
    perAddress: 100,   // failures from one client address, for any account
    window: 900,       // seconds, from the first failure
));
```

When either count is reached, `attempt()` refuses for the rest of the window without checking the password. A
successful login clears the account's count. E-mail addresses are compared without case and surrounding spaces.

- The client address is the connection's IP. Behind a proxy, pass `addressOf: static fn(Request $r): string => ...`
  that reads your proxy's header, and trust that header only from your proxy.
- The counts are kept in the server's memory (at most 100,000 accounts and as many addresses). They start afresh when
  the server restarts, and several servers count apart.

> **Note:** a stranger can lock an account for the window by failing on purpose. Keep the window short, or count
> per address only (`perAccount: PHP_INT_MAX`) if that matters more to you.

## API tokens

Programs send `Authorization: Bearer <token>`. Make tokens with `ApiTokens`, and store only their hash:

```php
$token = ApiTokens::create();        // rpt_ and 43 characters: show it once
$db->saveToken($userId, ApiTokens::hash($token));
```

Your provider implements `TokenUserProvider` and finds the user by that hash (`findByTokenHash()`). A request with a
bearer token uses the token only, never the session; a wrong token is no user. To revoke a token, delete its hash.

A program with a token and no cookie cannot be forged, so the sample exempts such requests from the CSRF check.

## Limits

- Logging in on another device does not log out the others, and changing a password does not end other sessions.
- There is no "remember me" cookie; a login lasts as long as the session ([Sessions](sessions.md#limits)).
- Signing up, password reset and e-mail confirmation are yours to build. [Signed URLs](url-generation.md#signed-urls)
  make good reset and confirmation links.

## See also

- `examples/web-app`: a whole site with sign-up, login, forms with validation and CSRF, signed links, API tokens and traces
- [Sessions](sessions.md), [CSRF protection](csrf.md), [Calling workers](calling-workers.md)
- [`Authenticator`](../api/Auth.md#authenticator) in the API reference
