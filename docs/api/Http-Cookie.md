# `Raphp\Http\Cookie`

Generated from the code; do not edit by hand ([index](README.md)).

## CookieAttributes

`final readonly class Raphp\Http\Cookie\CookieAttributes`

The attributes of a `set-cookie` line (plan P10.11, in place of Amp's), changed by `with…` methods that return a copy.
`self::default()` is HttpOnly and nothing else; `self::empty()` has nothing at all.

Constants:

- `SAMESITE_NONE = 'None'`
- `SAMESITE_LAX = 'Lax'`
- `SAMESITE_STRICT = 'Strict'`

### CookieAttributes::default()

```php
public static function default(): Raphp\Http\Cookie\CookieAttributes
```

HttpOnly, and nothing else.

### CookieAttributes::empty()

```php
public static function empty(): Raphp\Http\Cookie\CookieAttributes
```

No attribute at all.

### CookieAttributes::withPath()

```php
public function withPath(string $path): Raphp\Http\Cookie\CookieAttributes
```

- `@throws` InvalidCookieException for a path with a control character or a semicolon

### CookieAttributes::withDomain()

```php
public function withDomain(string $domain): Raphp\Http\Cookie\CookieAttributes
```

- `@throws` InvalidCookieException for a domain with a control character or a semicolon

### CookieAttributes::withSameSite()

```php
public function withSameSite(string $sameSite): Raphp\Http\Cookie\CookieAttributes
```

- `@param` string $sameSite None, Lax or Strict, in any case
- `@throws` InvalidCookieException for anything else

### CookieAttributes::withoutSameSite()

```php
public function withoutSameSite(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withMaxAge()

```php
public function withMaxAge(int $maxAge): Raphp\Http\Cookie\CookieAttributes
```

- `@param` int $maxAge seconds; 0 or less tells the browser to drop the cookie now

### CookieAttributes::withoutMaxAge()

```php
public function withoutMaxAge(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withExpiry()

```php
public function withExpiry(DateTimeInterface $expiry): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withoutExpiry()

```php
public function withoutExpiry(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withSecure()

```php
public function withSecure(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withoutSecure()

```php
public function withoutSecure(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withHttpOnly()

```php
public function withHttpOnly(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::withoutHttpOnly()

```php
public function withoutHttpOnly(): Raphp\Http\Cookie\CookieAttributes
```

### CookieAttributes::getPath()

```php
public function getPath(): string
```

### CookieAttributes::getDomain()

```php
public function getDomain(): string
```

### CookieAttributes::getMaxAge()

```php
public function getMaxAge(): ?int
```

### CookieAttributes::getExpiry()

```php
public function getExpiry(): ?DateTimeImmutable
```

### CookieAttributes::isSecure()

```php
public function isSecure(): bool
```

### CookieAttributes::isHttpOnly()

```php
public function isHttpOnly(): bool
```

### CookieAttributes::getSameSite()

```php
public function getSameSite(): ?string
```

### CookieAttributes::toString()

```php
public function toString(): string
```

- `@return` string the attributes as they follow `name=value` in a `set-cookie` line, each after `; `

### CookieAttributes::__toString()

```php
public function __toString(): string
```

## InvalidCookieException

`final class Raphp\Http\Cookie\InvalidCookieException` extends `InvalidArgumentException`

A cookie name or value that cannot go in a `cookie` or `set-cookie` line (plan P10.11).

## RequestCookie

`final readonly class Raphp\Http\Cookie\RequestCookie`

A cookie the client sent: a name and a value (plan P10.11, in place of Amp's). The name is an RFC 6265 token, the
value cookie-octets (no space, quote, comma, semicolon or backslash).

### RequestCookie::__construct()

```php
public function __construct(public string $name, public string $value = '')
```

- `@throws` InvalidCookieException for a name or value that cannot be a cookie's

### RequestCookie::getName()

```php
public function getName(): string
```

### RequestCookie::getValue()

```php
public function getValue(): string
```

### RequestCookie::toString()

```php
public function toString(): string
```

- `@return` string `name=value`, as in a `cookie` line

### RequestCookie::__toString()

```php
public function __toString(): string
```

## ResponseCookie

`final readonly class Raphp\Http\Cookie\ResponseCookie`

A cookie to set: a name, a value and its `CookieAttributes` (plan P10.11, in place of Amp's). Without
attributes it is HttpOnly and nothing else. `toString()` gives the `set-cookie` line.

Properties:

- `readonly Raphp\Http\Cookie\CookieAttributes $attributes`

### ResponseCookie::__construct()

```php
public function __construct(
    public string $name,
    public string $value = '',
    ?Raphp\Http\Cookie\CookieAttributes $attributes = NULL,
)
```

- `@throws` InvalidCookieException for a name or value that cannot be a cookie's

### ResponseCookie::getName()

```php
public function getName(): string
```

### ResponseCookie::getValue()

```php
public function getValue(): string
```

### ResponseCookie::getAttributes()

```php
public function getAttributes(): Raphp\Http\Cookie\CookieAttributes
```

### ResponseCookie::withValue()

```php
public function withValue(string $value): Raphp\Http\Cookie\ResponseCookie
```

- `@throws` InvalidCookieException

### ResponseCookie::withAttributes()

```php
public function withAttributes(Raphp\Http\Cookie\CookieAttributes $attributes): Raphp\Http\Cookie\ResponseCookie
```

### ResponseCookie::toString()

```php
public function toString(): string
```

- `@return` string the `set-cookie` line's value: `name=value` and the attributes

### ResponseCookie::__toString()

```php
public function __toString(): string
```
