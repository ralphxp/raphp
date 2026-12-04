# `Raphp\Auth`

Generated from the code; do not edit by hand ([index](README.md)).

## ApiTokens

`final class Raphp\Auth\ApiTokens`

API tokens for programs (plan P9.6): long random secrets sent as `Authorization: Bearer <token>`. Give the token to
its owner once and store only its hash; a stolen database then holds no usable token. The tokens are random enough
that a fast hash is safe for them, unlike passwords.

```php
$token = ApiTokens::create();             // show this once
$db->insert($userId, ApiTokens::hash($token));
```

Constants:

- `PREFIX = 'rpt_'`: The prefix of every token, which helps secret scanners find leaked ones.

### ApiTokens::create()

```php
public static function create(): string
```

A new token: the prefix and 43 URL-safe characters (32 random bytes).

### ApiTokens::hash()

```php
public static function hash(string $token): string
```

The hash to store and to look the token up by: 64 hexadecimal digits.

## Authenticatable

`interface Raphp\Auth\Authenticatable`

A user that can log in (plan P9.6). Your own user class implements it; Raphp stores only `self::authId()` in the
session and never keeps the user object between requests.

### Authenticatable::authId()

```php
abstract public function authId(): string
```

The id kept in the session and given back to `UserProvider::findById()`: stable, never reused.

### Authenticatable::passwordHash()

```php
abstract public function passwordHash(): ?string
```

The stored password hash (`PasswordHasher::hash()`), or null when this user cannot log in with a password.

## Authenticator

`final class Raphp\Auth\Authenticator`

Logging in and out, and who is logged in (plan P9.6). It works over `Session` (add the `Sessions` middleware)
and, for programs, over API tokens (`Authorization: Bearer`, see `ApiTokens`).

```php
$auth = new Authenticator($users, new WorkerPasswordHasher($supervisor));
$result = $auth->attempt($request, $form->value('email'), $form->value('password'));
$auth->user($request);                                   // the logged-in user, or null
$server->route('GET', '/account', $auth->protect($account, loginPath: '/login'));
```

- Passwords are checked by the `PasswordHasher`; give it a `WorkerPasswordHasher` so the server's loop
  never waits on the hash.
- An unknown login is checked against a dummy hash, so it takes as long as a wrong password and the answer does not
  tell which accounts exist.
- Logging in gives the session a new id (an id seen or planted earlier is worth nothing) and a new CSRF token.
- Failed logins are counted per account and per address by a `LoginThrottle`.

Constants:

- `SESSION_KEY = '' . "\0" . 'raphp.auth'`: The session key that holds the logged-in user's `Authenticatable::authId()`.

### Authenticator::__construct()

```php
public function __construct(
    private readonly Raphp\Auth\UserProvider $users,
    private readonly Raphp\Auth\PasswordHasher $passwords,
    private readonly ?Raphp\Auth\LoginThrottle $throttle = new \Raphp\Auth\LoginThrottle(),
    ?Closure $addressOf = NULL,
)
```

- `@param` LoginThrottle|null $throttle counts failed logins; null turns throttling off
- `@param` (Closure(Request): string)|null $addressOf the client's address for the throttle; by default the connection's IP address (behind a proxy, read the proxy's header instead, and only from your proxy)

### Authenticator::attempt()

```php
public function attempt(Raphp\Http\Server\Request $request, string $login, string $password): Raphp\Auth\LoginResult
```

Checks a login and password and, when they match, logs the user in (`self::login()`). The same work is done
for an unknown login as for a wrong password. When the throttle refuses, the password is not checked.

- `@throws` LogicException when the request has no session (add the Sessions middleware)
- `@throws` SessionException when the session is over its size limit

### Authenticator::login()

```php
public function login(Raphp\Http\Server\Request $request, Raphp\Auth\Authenticatable $user): void
```

Logs a user in without a password: after signing up, or after another check of yours. The session gets a new id
and a new CSRF token.

- `@throws` LogicException when the request has no session
- `@throws` SessionException when the session is over its size limit

### Authenticator::logout()

```php
public function logout(Raphp\Http\Server\Request $request): void
```

Logs out: the whole session ends, its cookie with it. Nothing happens when there is no session.

### Authenticator::user()

```php
public function user(Raphp\Http\Server\Request $request): ?Raphp\Auth\Authenticatable
```

The user of this request, or null: from a bearer token when the request has an `Authorization: Bearer` header
(and the provider is a `TokenUserProvider`), from the session otherwise. Looked up once per request.

### Authenticator::protect()

```php
public function protect(Raphp\Http\Server\RequestHandler|Closure $handler, ?string $loginPath = NULL): Raphp\Http\Server\RequestHandler
```

A handler that lets only logged-in users through to `$handler`. Others get a redirect to `$loginPath` (for
`GET` and `HEAD` without a token, when a path is given), with the page they wanted in `next`, or 401.

- `@param` RequestHandler|Closure(Request): Response $handler
- `@param` string|null $loginPath the login page, a path on this site such as `/login`; null always answers 401

### Authenticator::guard()

```php
public function guard(?string $loginPath = NULL): Raphp\Http\Server\Middleware
```

The same check as `self::protect()`, as a middleware: for `\Raphp\Http\HttpServer::addMiddleware()`,
which guards every route, or for a group of handlers.

### Authenticator::localPath()

```php
public static function localPath(?string $next, string $default = '/'): string
```

Where to go after logging in: `$next` when it is a path on this site (`/account?tab=2`), `$default` otherwise.
Use it on the `next` value of the login form, so the form cannot send visitors to another site.

## LoginResult

`final readonly class Raphp\Auth\LoginResult`

What `Authenticator::attempt()` found (plan P9.6).

### LoginResult::throttled()

```php
public function throttled(): bool
```

True when there were too many failures: answer 429 with a `Retry-After` header of `self::$retryAfter`.

## LoginThrottle

`final class Raphp\Auth\LoginThrottle`

Slows down password guessing (plan P9.6): it counts failed logins per account and per client address, and refuses
further attempts for the rest of the window once either count is reached. The account count stops guessing at one
user's password from many addresses; the address count stops one address trying many accounts.

The counts live in this process's memory, at most `$maxEntries` of each (the oldest windows are dropped first).
A success clears the account's count, not the address's.

### LoginThrottle::__construct()

```php
public function __construct(
    private readonly int $perAccount = 10,
    private readonly int $perAddress = 100,
    private readonly int $window = 900,
    private readonly int $maxEntries = 100000,
    ?Psr\Clock\ClockInterface $clock = NULL,
)
```

- `@param` int $perAccount failures allowed for one account in a window
- `@param` int $perAddress failures allowed from one address in a window
- `@param` int $window the window's length in seconds, from the first failure
- `@param` int $maxEntries the most accounts, and the most addresses, counted at once
- `@throws` InvalidArgumentException when a value is below 1

### LoginThrottle::retryAfter()

```php
public function retryAfter(string $login, string $address): int
```

Seconds until this login from this address may be tried again; 0 when it may be tried now.

### LoginThrottle::failed()

```php
public function failed(string $login, string $address): void
```

Counts a failed login.

### LoginThrottle::succeeded()

```php
public function succeeded(string $login): void
```

Clears the account's count after a successful login.

## PasswordHasher

`interface Raphp\Auth\PasswordHasher`

Hashes and checks passwords (plan P9.6). `SodiumPasswordHasher` does the work and blocks while it does;
`WorkerPasswordHasher` sends it to a worker process, which is what a server uses.

Constants:

- `MAX_BYTES = 4096`: The longest password accepted, in bytes.

### PasswordHasher::hash()

```php
abstract public function hash(string $password): string
```

A new hash of the password, with a fresh salt, to store.

- `@throws` InvalidArgumentException when the password is empty or longer than `self::MAX_BYTES`

### PasswordHasher::verify()

```php
abstract public function verify(string $hash, string $password): bool
```

True when the password matches the hash. False for any other hash, including one that is not a hash at all.

### PasswordHasher::needsRehash()

```php
abstract public function needsRehash(string $hash): bool
```

True when the hash was made with weaker settings than the current ones: hash the password again and store it.

## SodiumPasswordHasher

`final readonly class Raphp\Auth\SodiumPasswordHasher` implements `Raphp\Auth\PasswordHasher`

Argon2id password hashes from ext-sodium (plan P9.6). Each hash or check takes a set amount of time and memory on
purpose (about 0.2 s and 64 MiB with the default settings), so it blocks: use it in a worker process, through
`self::register()` and `WorkerPasswordHasher`, never in a request handler.

```php
// in the worker's entry script
(new SodiumPasswordHasher())->register($handlers);
```

Constants:

- `METHOD_HASH = 'raphp.password.hash'`: The RPC method names `self::register()` uses, which `WorkerPasswordHasher` calls.
- `METHOD_VERIFY = 'raphp.password.verify'`
- `METHOD_NEEDS_REHASH = 'raphp.password.needsRehash'`
- `MIN_OPS = 1`: libsodium's lowest settings for Argon2id: 1 pass, 8 KiB.
- `MIN_MEMORY = 8192`

### SodiumPasswordHasher::__construct()

```php
public function __construct(
    private int $opsLimit = Raphp\Auth\SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
    private int $memLimit = Raphp\Auth\SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
)
```

- `@param` int $opsLimit passes over the memory; at least `self::MIN_OPS`
- `@param` int $memLimit bytes of memory per hash; at least `self::MIN_MEMORY`
- `@throws` InvalidArgumentException when a limit is below libsodium's minimum

### SodiumPasswordHasher::hash()

```php
public function hash(string $password): string
```

### SodiumPasswordHasher::verify()

```php
public function verify(string $hash, string $password): bool
```

### SodiumPasswordHasher::needsRehash()

```php
public function needsRehash(string $hash): bool
```

### SodiumPasswordHasher::register()

```php
public function register(Raphp\Rpc\HandlerRegistry $handlers): void
```

Answers `WorkerPasswordHasher`'s calls: call it in the entry script of the worker that hashes passwords.

## TokenUserProvider

`interface Raphp\Auth\TokenUserProvider` extends `Raphp\Auth\UserProvider`

A `UserProvider` that also knows API tokens (plan P9.6). Store only the hash of each token
(`ApiTokens::hash()`), never the token itself.

### TokenUserProvider::findByTokenHash()

```php
abstract public function findByTokenHash(string $hash): ?Raphp\Auth\Authenticatable
```

The user who owns the token with this hash (64 hexadecimal digits), or null when there is none or it was revoked.

## UserProvider

`interface Raphp\Auth\UserProvider`

Where users come from (plan P9.6): your database, a file, a directory service. The application owns its users;
`Authenticator` only asks for them. Both methods may wait on I/O.

### UserProvider::findById()

```php
abstract public function findById(string $id): ?Raphp\Auth\Authenticatable
```

The user with this `Authenticatable::authId()`, or null when there is none any more.

### UserProvider::findByLogin()

```php
abstract public function findByLogin(string $login): ?Raphp\Auth\Authenticatable
```

The user who logs in with this name or e-mail address, as typed in the login form; null when there is none.

## WorkerPasswordHasher

`final readonly class Raphp\Auth\WorkerPasswordHasher` implements `Raphp\Auth\PasswordHasher`

Hashes and checks passwords in a worker process (plan P9.6), so the server's event loop never waits on Argon2id.
The worker registers a `SodiumPasswordHasher` (`SodiumPasswordHasher::register()`); the settings live
there. A pool of workers checks that many passwords at once.

```php
$supervisor->register(new WorkerDefinition('passwords', (new SelfCommand())->resolve(__DIR__ . '/password-worker.php'), pool: 2));
$passwords = new WorkerPasswordHasher($supervisor, 'passwords');
```

### WorkerPasswordHasher::__construct()

```php
public function __construct(
    private Raphp\Supervisor\Supervisor $supervisor,
    private string $worker = 'passwords',
    private float $timeout = 10.0,
)
```

- `@param` float $timeout seconds to wait for each answer once a worker has the call

### WorkerPasswordHasher::hash()

```php
public function hash(string $password): string
```

- `@throws` RpcException when the worker cannot answer

### WorkerPasswordHasher::verify()

```php
public function verify(string $hash, string $password): bool
```

- `@throws` RpcException when the worker cannot answer

### WorkerPasswordHasher::needsRehash()

```php
public function needsRehash(string $hash): bool
```

- `@throws` RpcException when the worker cannot answer
