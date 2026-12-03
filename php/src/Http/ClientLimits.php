<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;

/**
 * The limits of an {@see HttpClient}, applied to every request it sends (a request's own settings are replaced). For
 * other limits, make another client. Sizes are bytes, times seconds.
 *
 * - `responseBytes`: the most of a response body that is read; past it, reading the body fails (the rest is not read).
 * - `headerBytes`: the most of a response's headers (HTTP/1).
 * - `connectTimeout`: to open the connection, one attempt.
 * - `transferTimeout`: the whole exchange after connecting, the body included.
 * - `inactivityTimeout`: the longest wait for the next bytes of a response.
 * - `redirects`: how many redirects are followed; 0 hands every redirect back as it is.
 * - `connectionsPerHost`: connections open at once to one scheme, host and port; more requests wait for one.
 */
final readonly class ClientLimits
{
    public function __construct(
        public int $responseBytes = 10 * 1024 * 1024,
        public int $headerBytes = 32 * 1024,
        public float $connectTimeout = 10.0,
        public float $transferTimeout = 60.0,
        public float $inactivityTimeout = 15.0,
        public int $redirects = 5,
        public int $connectionsPerHost = 8,
    ) {
        foreach (['responseBytes' => $responseBytes, 'headerBytes' => $headerBytes, 'connectionsPerHost' => $connectionsPerHost] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("ClientLimits: {$name} must be at least 1");
            }
        }
        foreach (['connectTimeout' => $connectTimeout, 'transferTimeout' => $transferTimeout, 'inactivityTimeout' => $inactivityTimeout] as $name => $value) {
            if (!is_finite($value) || $value <= 0) {
                throw new InvalidArgumentException("ClientLimits: {$name} must be a positive number of seconds");
            }
        }
        if ($redirects < 0 || $redirects > 20) {
            throw new InvalidArgumentException('ClientLimits: redirects must be 0 to 20');
        }
    }
}
