<?php

declare(strict_types=1);

namespace Raphp\Tests\Tracing;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Rpc\Middleware\TraceIdMiddleware;
use Raphp\Rpc\MiddlewareStack;
use Raphp\Rpc\RpcRequest;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\PeerPair;
use Raphp\Tracing\Trace;
use Raphp\Tracing\TraceContext;
use Raphp\Tracing\TraceProcessor;

/**
 * The trace crosses an RPC call (plan P9.7): the handler runs as a child of the caller's span, and its log lines carry
 * the caller's trace. A call without a trace, or with a bare id as older peers send, still works.
 */
final class RpcTracingTest extends AsyncTestCase
{
    public function testTheHandlerContinuesTheCallersTrace(): void
    {
        $pair = PeerPair::open();
        $logs = new MemoryHandler();
        $logger = new Logger('worker', [$logs], [new TraceProcessor()]);
        $pair->serverHandlers->register('work', static function (RpcRequest $request) use ($logger): array {
            $logger->info('working');
            $context = Trace::current();

            return [$request->trace, $context?->traceId, $context?->parentSpanId, $context?->spanId];
        });

        try {
            $caller = TraceContext::start();
            $result = Trace::run($caller, static fn(): mixed => $pair->client->call('work'));
            self::assertIsArray($result);
            [$wire, $trace, $parent, $span] = $result;

            self::assertSame($caller->toWire(), $wire);
            self::assertSame($caller->traceId, $trace);
            self::assertSame($caller->spanId, $parent);
            self::assertNotSame($caller->spanId, $span);
            self::assertSame(['trace' => $caller->traceId, 'span' => $span], $logs->getRecords()[0]->context);

            self::assertSame([null, null, null, null], $pair->client->call('work'), 'no trace: none on the other side');
            self::assertSame([], $logs->getRecords()[1]->context);
        } finally {
            $pair->close();
        }
    }

    public function testABareTraceIdFromAnOlderPeer(): void
    {
        $pair = PeerPair::open(clientOutbound: new MiddlewareStack([new TraceIdMiddleware()]));
        $pair->serverHandlers->register('work', static fn(RpcRequest $request): array => [$request->trace, Trace::current()?->traceId, Trace::current()?->parentSpanId]);

        try {
            $result = $pair->client->call('work');
            self::assertIsArray($result);
            self::assertIsString($result[0]);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $result[0]);
            self::assertSame([$result[0], $result[0], null], $result, 'the id is the trace; no parent span');
        } finally {
            $pair->close();
        }
    }
}
