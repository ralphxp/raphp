<?php

declare(strict_types=1);

namespace Raphp\Tracing;

/** A span being recorded (plan P9.7): given to the work of {@see Tracer::span()}, which may add attributes to it. */
final class Span
{
    /** @var array<string, scalar|null> */
    private array $attributes = [];

    /** @internal made by {@see Tracer::span()} */
    public function __construct(public readonly string $name, public readonly TraceContext $context) {}

    /** Adds a value to the span's log line, such as a status code or a row count. */
    public function set(string $key, string|int|float|bool|null $value): void
    {
        $this->attributes[$key] = $value;
    }

    /** @return array<string, scalar|null> */
    public function attributes(): array
    {
        return $this->attributes;
    }
}
