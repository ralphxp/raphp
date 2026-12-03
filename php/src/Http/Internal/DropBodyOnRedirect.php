<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Amp\Cancellation;
use Amp\Http\Client\ApplicationInterceptor;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;

/**
 * Sends a redirect's follow-up without the original body. Amp's FollowRedirects turns a POST answered 301, 302 or 303
 * into a GET but keeps the POST's body (F80); RFC 9110 15.4.4 says the follow-up has none. It sits inside
 * FollowRedirects, so it sees every request; it acts only when a redirect has changed the method the caller chose
 * (recorded by the client under {@see self::METHOD}), so a caller's own GET with a body is left alone.
 *
 * @internal
 */
final readonly class DropBodyOnRedirect implements ApplicationInterceptor
{
    public const string METHOD = 'raphp.http.method';

    public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response
    {
        if ($request->hasAttribute(self::METHOD) && $request->getAttribute(self::METHOD) !== $request->getMethod()) {
            $request->setBody('');
        }

        return $httpClient->request($request, $cancellation);
    }
}
