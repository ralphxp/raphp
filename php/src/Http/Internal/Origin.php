<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Raphp\Http\Uri;
use Throwable;

/**
 * The origin of a web address, as {@see \Raphp\Http\CsrfProtection} and {@see \Raphp\Http\Cors} compare them.
 *
 * @internal
 */
final class Origin
{
    private function __construct() {}

    /** `scheme://host[:port]` of an http or https URL, in lower case and without the default port; null when it has none. */
    public static function of(string $url): ?string
    {
        try {
            $uri = Uri::parse($url);
        } catch (Throwable) {
            return null;
        }
        $scheme = strtolower($uri->getScheme());
        $host = strtolower($uri->getHost());
        if (!\in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = $uri->getPort();
        $default = $scheme === 'https' ? 443 : 80;

        return "{$scheme}://{$host}" . ($port === null || $port === $default ? '' : ":{$port}");
    }
}
