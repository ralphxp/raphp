<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Amp\Cancellation;
use Amp\Http\Client\ApplicationInterceptor;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;

/**
 * Sends a request once more when it failed before any of it reached the server, which is what happens when a pooled
 * keep-alive connection was closed by the server just before it was used. That is always safe to repeat.
 *
 * Amp's own RetryRequests also repeats any GET, HEAD, PUT or DELETE that failed, a timed-out one included, so a
 * timeout would pass three times before the caller heard of it; the client uses this instead.
 *
 * @internal
 */
final readonly class RetryUnprocessed implements ApplicationInterceptor
{
    public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response
    {
        $copy = clone $request;
        try {
            return $httpClient->request($request, $cancellation);
        } catch (HttpException $error) {
            if (!$request->isUnprocessed()) {
                throw $error;
            }
        }

        return $httpClient->request($copy, $cancellation);
    }
}
