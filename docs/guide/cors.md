# CORS

A browser stops a page on one site from reading the answers of another site. CORS (cross-origin resource sharing)
is how a server says which other sites may read them. You need it when a page served from `https://app.example.com`
calls your API at `https://api.example.com`, or when a front end on `http://localhost:5173` calls your server on
`:8080`.

`Raphp\Http\Cors` is a middleware that follows the rules of the Fetch standard:

```php
use Raphp\Http\Cors;

return static function (Routes $routes): void {
    $routes->middleware(new Cors(
        origins: ['https://app.example.com', 'http://localhost:5173'],
        methods: ['PUT', 'PATCH', 'DELETE'],          // GET, HEAD and POST are always allowed
        headers: ['content-type', 'authorization'],   // request headers a page may set
        exposedHeaders: ['x-request-id'],             // response headers a page may read
        credentials: true,                            // cookies and Authorization go with the requests
        maxAge: 600,                                  // how long a browser keeps a preflight's answer
    ));
    // routes...
};
```

## What it does

**A preflight is answered here.** Before a request that a plain form could not send (a `PUT`, a JSON body, an
`Authorization` header), the browser first asks with `OPTIONS` and `Access-Control-Request-Method`. `Cors` answers
before routing, so you need no `OPTIONS` routes:

- `204` with `Access-Control-Allow-Origin`, `-Methods`, `-Headers` and `-Max-Age` when the origin, the method and
  every header asked for are allowed;
- `403` with the reason (`CORS: the method DELETE is not allowed`) when one is not.

**Other requests are handled as usual.** When the `Origin` is allowed, the answer gets `Access-Control-Allow-Origin`
(and `-Credentials`, `-Expose-Headers`). When it is not, the request is still handled, without them, and the browser
keeps the answer from the page.

CORS decides what a page may *read*. It does not stop a request from being *sent*: a form on another site can still
post to you. Guard changes with [CSRF Protection](csrf.md) (for cookies) or tokens.

**`Vary: Origin`** is added to every answer that depends on the origin, so a cache keeps them apart.

## Origins

An origin is `scheme://host` or `scheme://host:port`, with no path: `https://app.example.com`,
`http://localhost:5173`. A mistake (`https://app.example.com/`, with a path; `app.example.com`, with no scheme) stops
the start.

`['*']` allows any origin, and the answer is `Access-Control-Allow-Origin: *`. That is fine for a public, read-only
API. It cannot go with `credentials: true`: any site could then read what your users see. Name the origins.

## With other middleware

Add `Cors` before the middleware that refuses requests, such as a [rate limit](rate-limits.md) or the CSRF check. A
refusal they throw (an `HttpErrorException`) passes through `Cors` and gets its headers, so the page can read the
`429` or `403` and say why. List `retry-after` in `exposedHeaders` if the page should read it.
