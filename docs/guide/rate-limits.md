# Rate Limits

`Raphp\Http\RateLimit` is a middleware that caps how many requests a client may make. Past the limit, the answer is
`429 Too Many Requests` with `Retry-After`, and the handler does not run.

```php
use Raphp\Http\RateLimit;
use Raphp\Http\RateLimitStrategy;

return static function (Routes $routes): void {
    $routes->middleware(new RateLimit(limit: 60, seconds: 60));   // 60 a minute per IP address
    // routes...
};
```

The `429` is an `HttpErrorException`, so the application's [error page](errors.md#error-pages) answers it, as HTML
or JSON: `Too many requests: try again in 42 seconds`.

## Two ways of counting

- **`RateLimitStrategy::FixedWindow`** (the default): `$limit` requests in `$seconds`, counted from a client's first
  request; then a new window starts. It is easy to explain. A client can send `$limit` requests at the end of one
  window and `$limit` more at the start of the next.
- **`RateLimitStrategy::TokenBucket`**: a bucket of `$limit` tokens, filled again at `$limit` every `$seconds`, and
  each request takes one. A client can send a burst of `$limit` at once, and then only at the steady rate.

```php
new RateLimit(limit: 20, seconds: 10, strategy: RateLimitStrategy::TokenBucket);   // bursts of 20, then 2 a second
```

`Retry-After` is the whole number of seconds until a request would pass: the end of the window, or the next token.

## Whose requests count together

By default, requests from one IP address count together. Give a `key` to count in another way. Return `null` to
let a request through without counting it:

```php
new RateLimit(100, 60, key: static function (Request $request): ?string {
    if ($request->getUri()->getPath() === '/health') {
        return null;                                   // never limited
    }

    return $request->getHeader('authorization')        // per API token
        ?? $request->getClient()->getRemoteAddress()->toString();
});
```

Behind a proxy, every request comes from the proxy's address. Read the client's address from the header your
proxy sets, and only from a proxy you run.

Keys are kept as hashes, so a token used as a key is not kept in memory.

## Limits of the limit

The counts live in the memory of the process:

- with [several HTTP processes](http-processes.md), each counts on its own, so a client gets up to `$limit` from
  each;
- a restart forgets them.

At most `maxKeys` (100,000 by default) clients are counted at once. Past that, the one seen least recently is
dropped and starts afresh, so a flood of new addresses cannot fill the memory.

Different routes can have different limits. Put a stricter `RateLimit` in a [group](routing.md#routes-files-groups-and-controllers) for the expensive
routes. For logins, use the [login throttle](authentication.md), which counts failures per account as well as per
address.
