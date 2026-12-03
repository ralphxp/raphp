<?php

declare(strict_types=1);

namespace Raphp\Async\Internal;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;

/**
 * The bridge between Raphp's async types and Amp's, while Amp packages remain (plan P10.2 to P10.12).
 *
 * Raphp's cancellations and exceptions already are Amp's (they extend them), so they pass into Amp unchanged. What
 * comes back the other way needs this: a cancellation an Amp interface hands us (`ReadableStream::read()` and the like),
 * and a `CancelledException` an Amp package made itself (its own timeouts). Deleted at P10.12 with the last Amp package.
 *
 * @internal
 */
final class AmpBridge
{
    /** Amp's cancellation interface, by name: for code that recognises a declared type (the RPC method binder). */
    public const string AMP_CANCELLATION = 'Amp\\Cancellation';

    /** A Raphp cancellation for any cancellation: Raphp's is returned as it is. */
    public static function cancellation(\Amp\Cancellation $cancellation): Cancellation
    {
        return $cancellation instanceof Cancellation ? $cancellation : new AmpCancellation($cancellation);
    }

    /** @return ($cancellation is null ? null : Cancellation) */
    public static function optional(?\Amp\Cancellation $cancellation): ?Cancellation
    {
        return $cancellation === null ? null : self::cancellation($cancellation);
    }

    /** A Raphp exception for any cancellation exception, with the same reason (previous exception). */
    public static function exception(\Amp\CancelledException $exception): CancelledException
    {
        return $exception instanceof CancelledException ? $exception : new CancelledException($exception->getPrevious());
    }

    /**
     * Runs `$work`, turning a cancellation exception Amp made into Raphp's.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws CancelledException
     */
    public static function call(Closure $work): mixed
    {
        try {
            return $work();
        } catch (\Amp\CancelledException $exception) {
            throw self::exception($exception);
        }
    }
}
