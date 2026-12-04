<?php

declare(strict_types=1);

namespace Raphp\Http;

use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Tracing\Span;
use Raphp\Tracing\Trace;
use Raphp\Tracing\TraceContext;
use Raphp\Tracing\Tracer;

/**
 * A trace for every request (plan P9.7): the request's id, in every log line written while it is handled, in calls
 * to workers and their log lines, and in the `X-Request-Id` response header; one `span http.request` line when it ends.
 * Add it first, so that it covers the other middleware.
 *
 * ```php
 * $server->addMiddleware(new RequestTracing(new Tracer($logger)));
 * // [..] raphp.INFO: span http.request {"trace":"4bf92f35...","span":"00f067aa...","parent":null,"ms":2.418,"status":"ok","method":"GET","path":"/users/42","code":200}
 * ```
 *
 * The id is made here unless `$trustHeaders` is true: then a valid `traceparent` (W3C Trace Context) or
 * `X-Request-Id` header from the client is continued. Trust them only behind a proxy that sets or clears them.
 */
final readonly class RequestTracing implements Middleware
{
    /** The response header that carries the request's id. */
    public const string HEADER = 'x-request-id';

    public function __construct(private Tracer $tracer, private bool $trustHeaders = false) {}

    /** The id of the request being handled: its trace id. Null outside a request (or without this middleware). */
    public static function id(): ?string
    {
        return Trace::current()?->traceId;
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        return $this->tracer->span('http.request', static function (Span $span) use ($request, $requestHandler): Response {
            $span->set('method', $request->getMethod());
            $span->set('path', $request->getUri()->getPath());
            $response = $requestHandler->handleRequest($request);
            $span->set('code', $response->getStatus());
            $response->setHeader(self::HEADER, $span->context->traceId);

            return $response;
        }, $this->incoming($request));
    }

    private function incoming(Request $request): TraceContext
    {
        if ($this->trustHeaders) {
            $parent = $request->getHeader('traceparent');
            $continued = $parent === null ? null : TraceContext::continueTraceparent($parent);
            if ($continued !== null) {
                return $continued;
            }
            $id = $request->getHeader(self::HEADER);
            if ($id !== null && preg_match(TraceContext::TRACE_ID_PATTERN, $id) === 1) {
                return TraceContext::start($id);
            }
        }

        return TraceContext::start();
    }
}
