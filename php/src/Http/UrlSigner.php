<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Crypto\Crypto;

/**
 * Signed URLs (plan P9.5): a link that stops working when anything in its path or query is changed, or when it has
 * expired. Make them with {@see UrlGenerator::signed()}; guard their routes with {@see self::protect()}.
 *
 * ```php
 * $signer = new UrlSigner([$key]);
 * $server->route('GET', '/invoices/{id}', $signer->protect($download), name: 'invoice');
 * $urls = $server->urls(base: 'https://example.org', signer: $signer);
 * $link = $urls->signed('invoice', ['id' => 7], seconds: 600);
 * // https://example.org/invoices/7?expires=1796240000&signature=...
 * ```
 *
 * The signature covers the path and the query, not the host, so a link keeps working behind a proxy. Keys are a list,
 * as for {@see Cookies}: the first signs, all are tried when checking.
 */
final readonly class UrlSigner
{
    /** @var list<string> */
    private array $keys;

    private ClockInterface $clock;

    /**
     * @param list<string> $keys secret keys of {@see Crypto::KEY_BYTES} bytes; at least one
     *
     * @throws InvalidArgumentException when there is no key or one has the wrong length
     */
    public function __construct(array $keys, ?ClockInterface $clock = null)
    {
        if ($keys === []) {
            throw new InvalidArgumentException('a URL signer needs a key: new UrlSigner([Crypto::newKey()])');
        }
        foreach ($keys as $key) {
            if (strlen($key) !== Crypto::KEY_BYTES) {
                throw new InvalidArgumentException('a URL signing key is ' . Crypto::KEY_BYTES . ' bytes long (Crypto::newKey())');
            }
        }
        $this->keys = array_map(static fn(string $key): string => Crypto::deriveKey($key, 'raphp.url.sign'), $keys);
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * Signs a path with its query (`/files/7?size=small`): adds `expires` and, last, `signature`.
     *
     * @throws InvalidArgumentException when `$seconds` is below 1 or the query already has `expires` or `signature`
     */
    public function sign(string $pathAndQuery, int $seconds): string
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException("a signed URL lasts 1 second or more, not {$seconds}");
        }
        [$path, $query] = array_pad(explode('?', $pathAndQuery, 2), 2, '');
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            if (in_array(explode('=', $pair, 2)[0], ['expires', 'signature'], true)) {
                throw new InvalidArgumentException('a signed URL adds expires and signature itself: leave them out of the query');
            }
        }
        $expires = $this->clock->now()->getTimestamp() + $seconds;
        $unsigned = $path . '?' . ($query === '' ? '' : "{$query}&") . "expires={$expires}";

        return $unsigned . '&signature=' . self::encode(Crypto::mac($this->keys[0], self::bound($unsigned)));
    }

    /** Why a request's URL is not a valid signed one, or null when it is. */
    public function check(Request $request): ?string
    {
        $uri = $request->getUri();
        $query = $uri->getQuery();
        $at = strrpos('&' . $query, '&signature=');
        if ($query === '' || $at === false) {
            return 'this link is not signed';
        }
        $unsigned = $uri->getPath() . '?' . substr($query, 0, max(0, $at - 1));
        $signature = substr($query, $at + strlen('signature='));
        try {
            $mac = sodium_base642bin($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            $mac = '';
        }
        $valid = false;
        foreach ($this->keys as $key) {
            $valid = $valid || Crypto::verifyMac($key, self::bound($unsigned), $mac);
        }
        if (!$valid) {
            return 'this link has been changed, or was not made here';
        }
        // signed by us, so it has our expires: the last parameter before the signature
        $expires = (int) substr($unsigned, (int) strrpos($unsigned, '=') + 1);
        if ($expires <= $this->clock->now()->getTimestamp()) {
            return 'this link has expired';
        }

        return null;
    }

    /**
     * A handler that lets a request through to `$handler` only with a valid signed URL, and answers 403 with the
     * reason otherwise.
     *
     * @param RequestHandler|Closure(Request): Response $handler
     */
    public function protect(RequestHandler|Closure $handler): RequestHandler
    {
        $inner = $handler instanceof RequestHandler ? $handler : new ClosureRequestHandler($handler);

        return new ClosureRequestHandler(function (Request $request) use ($inner): Response {
            $refusal = $this->check($request);
            if ($refusal !== null) {
                return new Response(HttpStatus::FORBIDDEN, ['content-type' => 'text/plain; charset=utf-8'], ucfirst($refusal) . ".\n");
            }

            return $inner->handleRequest($request);
        });
    }

    private static function bound(string $unsigned): string
    {
        return "raphp.url\0{$unsigned}";
    }

    private static function encode(string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }
}
