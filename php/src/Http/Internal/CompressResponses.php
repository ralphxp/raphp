<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

use function Raphp\Stream\buffer;

use Raphp\Stream\CompressingStream;
use Raphp\Stream\ReadableBuffer;

/**
 * Compresses responses with gzip (plan P10.11, in place of Amp's compression middleware), the outermost layer of
 * {@see \Raphp\Http\HttpServer} when `ServerLimits::$compression` is on. A response is compressed when the client
 * accepts gzip, its type is text (`text/*`, JSON, JavaScript, XML), it is not encoded already, it does not say
 * `no-transform`, and its body is at least {@see self::MINIMUM_BYTES} long (or a stream of unknown length). A stream is
 * compressed as it comes, each piece flushed, so a live feed still arrives piece by piece (F120).
 *
 * @internal
 */
final readonly class CompressResponses implements Middleware
{
    /** Below this a body is sent as it is: the gzip header and trailer alone are 18 bytes (Amp's number). */
    public const int MINIMUM_BYTES = 860;

    private const string TEXT = '#^(?:text/[^;]+|[^/;]+/(?:[^;+]+\+)?xml|[^/;]+/(?:[^;+]+\+)?json|application/(?:x-)?javascript)\s*(?:;|$)#i';

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        $response = $requestHandler->handleRequest($request);
        $status = $response->getStatus();
        if (
            $request->getMethod() === 'HEAD'
            || $status < 200 || $status === 204 || $status === 304
            || $response->getUpgradeHandler() !== null
            || $response->hasHeader('content-encoding')
            || preg_match(self::TEXT, $response->getHeader('content-type') ?? '') !== 1
            || str_contains(strtolower(implode(',', $response->getHeaderArray('cache-control'))), 'no-transform')
            || !self::acceptsGzip($request->getHeaderArray('accept-encoding'))
        ) {
            return $response;
        }
        $body = $response->getBody();
        if ($body instanceof ReadableBuffer) {
            $whole = buffer($body);
            if (strlen($whole) < self::MINIMUM_BYTES) {
                $response->setBody($whole);

                return $response;
            }
            $response->setBody((string) gzencode($whole, 6));
        } else {
            $length = $response->getHeader('content-length');
            if ($length !== null && ctype_digit($length) && (int) $length < self::MINIMUM_BYTES) {
                return $response;
            }
            $response->setBody(new CompressingStream($body, flushEachChunk: true));
        }
        $response->removeHeader('content-length');
        $response->setHeader('content-encoding', 'gzip');
        $vary = $response->getHeaderArray('vary');
        if (!in_array('accept-encoding', array_map(strtolower(...), array_map(trim(...), explode(',', implode(',', $vary)))), true)) {
            $response->addHeader('vary', 'accept-encoding');
        }

        return $response;
    }

    /** @param list<string> $values the request's `accept-encoding` lines */
    private static function acceptsGzip(array $values): bool
    {
        $any = null;
        foreach (explode(',', strtolower(implode(',', $values))) as $item) {
            $parts = array_map(trim(...), explode(';', $item));
            $quality = 1.0;
            foreach (array_slice($parts, 1) as $parameter) {
                if (preg_match('/^q\s*=\s*([0-9.]+)$/', $parameter, $q) === 1) {
                    $quality = (float) $q[1];
                }
            }
            if ($parts[0] === 'gzip' || $parts[0] === 'x-gzip') {
                return $quality > 0.0;
            }
            if ($parts[0] === '*') {
                $any = $quality > 0.0;
            }
        }

        return $any ?? false;
    }
}
