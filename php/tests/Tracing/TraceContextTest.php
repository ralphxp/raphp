<?php

declare(strict_types=1);

namespace Raphp\Tests\Tracing;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Ipc\Message\Validation;
use Raphp\Tracing\TraceContext;

/** Trace contexts (plan P9.7): ids, children, and what crosses to another process or comes from a client. */
final class TraceContextTest extends TestCase
{
    public function testANewTraceAndItsParts(): void
    {
        $root = TraceContext::start();
        $child = $root->child();

        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $root->traceId);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $root->spanId);
        self::assertNull($root->parentSpanId);
        self::assertSame($root->traceId, $child->traceId);
        self::assertSame($root->spanId, $child->parentSpanId);
        self::assertNotSame($root->spanId, $child->spanId);
        self::assertNotSame($root->traceId, TraceContext::start()->traceId);
        self::assertSame('req-42', TraceContext::start('req-42')->traceId);
    }

    public function testTheWireFormContinuesTheTrace(): void
    {
        $sender = TraceContext::start();
        $wire = $sender->toWire();
        Validation::trace($wire); // what the envelope accepts, from old peers too

        self::assertSame("{$sender->traceId}.{$sender->spanId}", $wire);
        $receiver = TraceContext::continueWire($wire);
        self::assertNotNull($receiver);
        self::assertSame($sender->traceId, $receiver->traceId);
        self::assertSame($sender->spanId, $receiver->parentSpanId);
        self::assertNotSame($sender->spanId, $receiver->spanId);
    }

    public function testOlderAndOddWireValues(): void
    {
        $old = TraceContext::continueWire('9f2c4a1b7d3e5f60'); // a trace id alone, as TraceIdMiddleware sends
        self::assertNotNull($old);
        self::assertSame('9f2c4a1b7d3e5f60', $old->traceId);
        self::assertNull($old->parentSpanId);

        $dotted = TraceContext::continueWire('a.b.c');
        self::assertSame(['a.b.c', null], [$dotted?->traceId, $dotted?->parentSpanId], 'no span id after the last dot: all of it is the trace id');
        $upper = TraceContext::continueWire('abc.0123456789ABCDEF');
        self::assertSame(['abc.0123456789ABCDEF', null], [$upper?->traceId, $upper?->parentSpanId]);
        self::assertNull(TraceContext::continueWire(''));
        self::assertNull(TraceContext::continueWire('has space'));
        // A span id after a part that is no trace id: not taken as a parent, and nothing thrown.
        self::assertNull(TraceContext::continueWire('has space.0123456789abcdef'));
        self::assertSame('.0123456789abcdef', TraceContext::continueWire('.0123456789abcdef')?->traceId);
        self::assertNull(TraceContext::continueWire(str_repeat('a', 65)));

        $long = TraceContext::start(str_repeat('x', 48));
        self::assertSame(str_repeat('x', 48), $long->toWire(), 'too long for both: the trace id alone');
        $fits = TraceContext::start(str_repeat('x', 47));
        self::assertSame(64, strlen($fits->toWire()));
    }

    public function testTraceparent(): void
    {
        $context = TraceContext::continueTraceparent('00-4BF92F3577B34DA6A3CE929D0E0E4736-00f067aa0ba902b7-01 ');
        self::assertNotNull($context);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $context->traceId);
        self::assertSame('00f067aa0ba902b7', $context->parentSpanId);
        self::assertSame("00-4bf92f3577b34da6a3ce929d0e0e4736-{$context->spanId}-01", $context->traceparent());
        self::assertNull(TraceContext::start('req-42')->traceparent(), 'not a W3C trace id');

        foreach ([
            '00-00000000000000000000000000000000-00f067aa0ba902b7-01',
            '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01',
            '00-4bf92f3577b34da6a3ce929d0e0e473-00f067aa0ba902b7-01',
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '',
        ] as $bad) {
            self::assertNull(TraceContext::continueTraceparent($bad), $bad);
        }
    }

    public function testIdsAreChecked(): void
    {
        foreach ([['', '0123456789abcdef', null], ['a b', '0123456789abcdef', null], ['a', '0123456789ABCDEF', null], ['a', '0123', null], ['a', '0123456789abcdef', 'x']] as [$trace, $span, $parent]) {
            try {
                new TraceContext($trace, $span, $parent);
                self::fail("accepted {$trace} {$span}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
