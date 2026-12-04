<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\Cookie\CookieAttributes;
use Amp\Http\Cookie\InvalidCookieException;
use Amp\Http\Cookie\ResponseCookie;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Crypto\Crypto;
use Raphp\Crypto\CryptoException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

/**
 * Reading and setting cookies with safe defaults (plan P9.1): `HttpOnly`, `SameSite=Lax`, `Path=/`, and `Secure` when
 * the request came over TLS. Three kinds:
 *
 * - **plain** ({@see self::get()}, {@see self::set()}): the value as you set it; anyone can read and change it;
 * - **signed** ({@see self::getSigned()}, {@see self::setSigned()}): readable by the browser, but a changed value, or
 *   one moved from another cookie, is refused;
 * - **sealed** ({@see self::getSealed()}, {@see self::setSealed()}): encrypted as well; the browser cannot read it.
 *
 * A signed or sealed cookie carries its own expiry, checked here: a browser that keeps it longer gains nothing.
 *
 * ```php
 * $cookies = new Cookies([$key]);          // 32-byte keys: the first signs and seals, all are tried when reading
 * $cookies->setSealed($request, $response, 'cart', json_encode($cart), maxAge: 86400);
 * $cart = $cookies->getSealed($request, 'cart');   // null when missing, changed, expired, or from another key
 * ```
 *
 * To change keys, put the new one first and keep the old one after it until the cookies it made have expired.
 */
final readonly class Cookies
{
    /** Browsers drop a cookie larger than this (name, value and attributes), silently. */
    public const int MAX_BYTES = 4096;

    private const string SIGNED_V1 = 's1';

    private const string SEALED_V1 = 'e1';

    /** @var list<string> keys derived for signing, the first used to write */
    private array $signingKeys;

    /** @var list<string> keys derived for sealing, the first used to write */
    private array $sealingKeys;

    private ClockInterface $clock;

    /**
     * @param list<string> $keys secret keys of {@see Crypto::KEY_BYTES} bytes (`Crypto::newKey()`); none is needed for
     *                           plain cookies only
     * @param bool|null $secure `Secure` on every cookie (true), never (false), or when the request came over TLS (null)
     * @param string|null $sameSite `Lax` (the default), `Strict`, `None` (needs `Secure`), or null for no attribute
     * @param string|null $domain the `Domain` attribute; null (the default) keeps the cookie to the exact host
     *
     * @throws InvalidArgumentException when a key or an option is not usable
     */
    public function __construct(
        array $keys = [],
        private ?bool $secure = null,
        private ?string $sameSite = 'Lax',
        private string $path = '/',
        private ?string $domain = null,
        ?ClockInterface $clock = null,
    ) {
        foreach ($keys as $key) {
            if (strlen($key) !== Crypto::KEY_BYTES) {
                throw new InvalidArgumentException('a cookie key is ' . Crypto::KEY_BYTES . ' bytes long (Crypto::newKey())');
            }
        }
        if ($sameSite !== null && !in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            throw new InvalidArgumentException("SameSite is Lax, Strict or None, not \"{$sameSite}\"");
        }
        if ($sameSite === 'None' && $secure === false) {
            throw new InvalidArgumentException('a SameSite=None cookie must be Secure');
        }
        if (!str_starts_with($path, '/')) {
            throw new InvalidArgumentException("a cookie path starts with /, not \"{$path}\"");
        }
        $this->signingKeys = array_map(static fn(string $key): string => Crypto::deriveKey($key, 'raphp.cookie.sign'), $keys);
        $this->sealingKeys = array_map(static fn(string $key): string => Crypto::deriveKey($key, 'raphp.cookie.seal'), $keys);
        $this->clock = $clock ?? new SystemClock();
    }

    /** A plain cookie's value, or null when the request has none. */
    public function get(Request $request, string $name): ?string
    {
        $value = $request->getCookie($name)?->getValue();

        return $value === null ? null : rawurldecode($value);
    }

    /**
     * Sets a plain cookie on the response. The value may be any text (it is encoded).
     *
     * @param int|null $maxAge seconds the browser keeps it; null for a cookie that ends with the browser session
     *
     * @throws InvalidArgumentException when the name is not a valid cookie name or the cookie is too large
     */
    public function set(Request $request, Response $response, string $name, string $value, ?int $maxAge = null): void
    {
        $this->put($request, $response, $name, rawurlencode($value), $maxAge);
    }

    /** Tells the browser to delete the cookie (any kind): an empty value that has already expired. */
    public function forget(Request $request, Response $response, string $name): void
    {
        $this->put($request, $response, $name, '', 0);
    }

    /**
     * A signed cookie's value, or null when it is missing, changed, made for another cookie name, signed with a key
     * that is not in the list, or expired.
     */
    public function getSigned(Request $request, string $name): ?string
    {
        $raw = $request->getCookie($name)?->getValue();
        if ($raw === null || $this->signingKeys === [] || !str_starts_with($raw, self::SIGNED_V1 . '.')) {
            return null;
        }
        $parts = explode('.', $raw);
        if (count($parts) !== 3) {
            return null;
        }
        $payload = self::decode($parts[1]);
        $mac = self::decode($parts[2]);
        if ($payload === null || $mac === null) {
            return null;
        }
        foreach ($this->signingKeys as $key) {
            if (Crypto::verifyMac($key, self::bound(self::SIGNED_V1, $name, $payload), $mac)) {
                return $this->unexpired($payload);
            }
        }

        return null;
    }

    /**
     * Sets a signed cookie: the browser can read the value, but not change it unnoticed.
     *
     * @param int|null $maxAge seconds it is valid, for the browser and checked here; null ends it with the browser session
     *
     * @throws InvalidArgumentException when there is no key, the name is not valid or the cookie is too large
     */
    public function setSigned(Request $request, Response $response, string $name, string $value, ?int $maxAge = null): void
    {
        if ($this->signingKeys === []) {
            throw new InvalidArgumentException('a signed cookie needs a key: new Cookies([$key])');
        }
        $payload = $this->expiring($value, $maxAge);
        $mac = Crypto::mac($this->signingKeys[0], self::bound(self::SIGNED_V1, $name, $payload));
        $this->put($request, $response, $name, self::SIGNED_V1 . '.' . self::encode($payload) . '.' . self::encode($mac), $maxAge);
    }

    /**
     * A sealed cookie's value, or null when it is missing, changed, made for another cookie name, sealed with a key
     * that is not in the list, or expired.
     */
    public function getSealed(Request $request, string $name): ?string
    {
        $raw = $request->getCookie($name)?->getValue();
        if ($raw === null || $this->sealingKeys === [] || !str_starts_with($raw, self::SEALED_V1 . '.')) {
            return null;
        }
        $sealed = self::decode(substr($raw, strlen(self::SEALED_V1) + 1));
        if ($sealed === null) {
            return null;
        }
        foreach ($this->sealingKeys as $key) {
            try {
                return $this->unexpired(Crypto::open($key, $sealed, self::bound(self::SEALED_V1, $name, '')));
            } catch (CryptoException) {
                // another key, or not ours
            }
        }

        return null;
    }

    /**
     * Sets a sealed cookie: encrypted and authenticated, so the browser can neither read nor change it.
     *
     * @param int|null $maxAge seconds it is valid, for the browser and checked here; null ends it with the browser session
     *
     * @throws InvalidArgumentException when there is no key, the name is not valid or the cookie is too large
     */
    public function setSealed(Request $request, Response $response, string $name, string $value, ?int $maxAge = null): void
    {
        if ($this->sealingKeys === []) {
            throw new InvalidArgumentException('a sealed cookie needs a key: new Cookies([$key])');
        }
        $sealed = Crypto::seal($this->sealingKeys[0], $this->expiring($value, $maxAge), self::bound(self::SEALED_V1, $name, ''));
        $this->put($request, $response, $name, self::SEALED_V1 . '.' . self::encode($sealed), $maxAge);
    }

    private function put(Request $request, Response $response, string $name, string $value, ?int $maxAge): void
    {
        if ($maxAge !== null && $maxAge < 0) {
            throw new InvalidArgumentException("a cookie's maxAge is 0 or more seconds, not {$maxAge}");
        }
        if ($name === '') {
            throw new InvalidArgumentException('a cookie needs a name');
        }
        $attributes = CookieAttributes::default()->withPath($this->path);
        if ($this->domain !== null) {
            $attributes = $attributes->withDomain($this->domain);
        }
        if ($this->sameSite !== null) {
            $attributes = $attributes->withSameSite($this->sameSite);
        }
        if ($this->secure ?? ($request->getUri()->getScheme() === 'https' || $this->sameSite === 'None')) {
            $attributes = $attributes->withSecure();
        }
        if ($maxAge === 0) {
            // Amp writes no Max-Age=0 (it skips a zero), so the cookie would live on: an expiry in the past instead.
            $attributes = $attributes->withExpiry(new \DateTimeImmutable('@0'));
        } elseif ($maxAge !== null) {
            $attributes = $attributes->withMaxAge($maxAge);
        }
        try {
            $cookie = new ResponseCookie($name, $value, $attributes);
        } catch (InvalidCookieException $invalid) {
            throw new InvalidArgumentException("\"{$name}\" cannot be a cookie: {$invalid->getMessage()}", previous: $invalid);
        }
        if (strlen($cookie->toString()) > self::MAX_BYTES) {
            throw new InvalidArgumentException("the cookie \"{$name}\" would be over " . self::MAX_BYTES . ' bytes, which browsers drop');
        }
        $response->setCookie($cookie);
    }

    /** The expiry (0: none) in front of the value, so that it is signed or sealed with it. */
    private function expiring(string $value, ?int $maxAge): string
    {
        $expires = $maxAge === null ? 0 : $this->clock->now()->getTimestamp() + $maxAge;

        return pack('J', $expires) . $value;
    }

    private function unexpired(string $payload): ?string
    {
        $expires = strlen($payload) >= 8 ? unpack('J', substr($payload, 0, 8)) : false;
        $expires = is_array($expires) && is_int($expires[1] ?? null) ? $expires[1] : -1;
        if ($expires !== 0 && $expires <= $this->clock->now()->getTimestamp()) {
            return null;
        }

        return substr($payload, 8);
    }

    /** What is authenticated: the format, the cookie's name and the payload, so a value cannot move to another name. */
    private static function bound(string $format, string $name, string $payload): string
    {
        return "raphp.cookie\0{$format}\0" . strlen($name) . "\0{$name}\0{$payload}";
    }

    private static function encode(string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    private static function decode(string $text): ?string
    {
        if ($text === '') {
            return null;
        }
        try {
            return sodium_base642bin($text, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
    }
}
