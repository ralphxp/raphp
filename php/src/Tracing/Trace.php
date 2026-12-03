<?php

declare(strict_types=1);

namespace Raphp\Tracing;

use Closure;
use Revolt\EventLoop\FiberLocal;

/**
 * The trace context of the running fiber (plan P9.7). Each request, and each call a worker serves, runs in its own
 * fiber with its own context; log lines and calls to workers made in that fiber carry it.
 *
 * A fiber started with `async()` does not inherit the context: wrap its closure with {@see self::wrap()}.
 */
final class Trace
{
    /** @var FiberLocal<?TraceContext>|null */
    private static ?FiberLocal $local = null;

    private function __construct() {}

    /** The context of the running fiber, or null outside any trace. */
    public static function current(): ?TraceContext
    {
        return self::local()->get();
    }

    /**
     * Runs `$work` with `$context` as the current context, and puts the previous one back after.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public static function run(?TraceContext $context, Closure $work): mixed
    {
        $local = self::local();
        $previous = $local->get();
        $local->set($context);
        try {
            return $work();
        } finally {
            $local->set($previous);
        }
    }

    /**
     * A closure that runs `$work` in the current context, wherever it is called: for `async()`.
     *
     * ```php
     * async(Trace::wrap(fn() => $supervisor->call('reports', 'build')));
     * ```
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return Closure(): T
     */
    public static function wrap(Closure $work): Closure
    {
        $context = self::current();

        return static fn(): mixed => self::run($context, $work);
    }

    /** @return FiberLocal<?TraceContext> */
    private static function local(): FiberLocal
    {
        if (self::$local === null) {
            /** @var FiberLocal<?TraceContext> $local */
            $local = new FiberLocal(static fn(): ?TraceContext => null);
            self::$local = $local;
        }

        return self::$local;
    }
}
