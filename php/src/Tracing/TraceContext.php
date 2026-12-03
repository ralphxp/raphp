<?php

declare(strict_types=1);

namespace Raphp\Tracing;

use InvalidArgumentException;

/**
 * Where a piece of work stands in a trace (plan P9.7): the trace it belongs to (one per request, also the request id),
 * its own span, and the span that started it. Immutable; {@see self::child()} gives the context of a part.
 */
final readonly class TraceContext
{
    /** A trace id: what log lines may carry, as in the IPC envelope's `trace` field. */
    public const string TRACE_ID_PATTERN = '/\A[A-Za-z0-9_.-]{1,64}\z/';

    private const string SPAN_ID_PATTERN = '/\A[0-9a-f]{16}\z/';

    /**
     * @throws InvalidArgumentException when an id does not have its form
     */
    public function __construct(public string $traceId, public string $spanId, public ?string $parentSpanId = null)
    {
        if (preg_match(self::TRACE_ID_PATTERN, $traceId) !== 1) {
            throw new InvalidArgumentException('a trace id is 1 to 64 characters from A-Z, a-z, 0-9, "_", "." and "-"');
        }
        foreach ([$spanId, $parentSpanId ?? str_repeat('0', 16)] as $span) {
            if (preg_match(self::SPAN_ID_PATTERN, $span) !== 1) {
                throw new InvalidArgumentException('a span id is 16 lowercase hexadecimal digits');
            }
        }
    }

    /** A new trace: a random 32-digit trace id (as W3C Trace Context has it) and its first span. */
    public static function start(?string $traceId = null): self
    {
        return new self($traceId ?? bin2hex(random_bytes(16)), self::newSpanId());
    }

    /** The context of a part of this work: the same trace, a new span whose parent is this one. */
    public function child(): self
    {
        return new self($this->traceId, self::newSpanId(), $this->spanId);
    }

    /**
     * What another process needs to continue the trace: `<trace id>.<span id>`, or the trace id alone when both would
     * not fit in 64 characters. It is what Raphp sends in the IPC envelope's `trace` field.
     */
    public function toWire(): string
    {
        return strlen($this->traceId) + 17 <= 64 ? "{$this->traceId}.{$this->spanId}" : $this->traceId;
    }

    /**
     * The context of work that continues a trace received from another process (a child of the sender's span). A value
     * that is only a trace id (as older peers send) starts a span without a parent; null when the value is not a
     * valid trace id at all.
     */
    public static function continueWire(string $wire): ?self
    {
        $dot = strrpos($wire, '.');
        if ($dot !== false && preg_match(self::SPAN_ID_PATTERN, substr($wire, $dot + 1)) === 1
            && preg_match(self::TRACE_ID_PATTERN, substr($wire, 0, $dot)) === 1) {
            return new self(substr($wire, 0, $dot), self::newSpanId(), substr($wire, $dot + 1));
        }

        return preg_match(self::TRACE_ID_PATTERN, $wire) === 1 ? self::start($wire) : null;
    }

    /**
     * The context of work that continues a W3C `traceparent` header (`00-<32 hex>-<16 hex>-<2 hex>`), or null when the
     * header is not one.
     */
    public static function continueTraceparent(string $header): ?self
    {
        if (preg_match('/\A[0-9a-f]{2}-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}\z/', strtolower(trim($header)), $match) !== 1
            || $match[1] === str_repeat('0', 32) || $match[2] === str_repeat('0', 16)) {
            return null;
        }

        return new self($match[1], self::newSpanId(), $match[2]);
    }

    /** This context as a W3C `traceparent` header for an outgoing request, or null when the trace id is not 32 hex digits. */
    public function traceparent(): ?string
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $this->traceId) === 1 ? "00-{$this->traceId}-{$this->spanId}-01" : null;
    }

    private static function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
