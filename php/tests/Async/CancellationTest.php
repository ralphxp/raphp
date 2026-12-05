<?php

declare(strict_types=1);

namespace Raphp\Tests\Async;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Async\NullCancellation;
use Raphp\Async\SignalCancellation;
use Raphp\Async\SignalException;
use Raphp\Async\TimeoutCancellation;
use Raphp\Async\TimeoutException;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Platform;
use Revolt\EventLoop;
use Revolt\EventLoop\CallbackType;
use RuntimeException;
use Throwable;

/** The cancellations of `Raphp\Async` (plan P10.2). */
final class CancellationTest extends AsyncTestCase
{
    public function testADeferredCancellationQueuesItsCallbacksWithOneException(): void
    {
        $source = new DeferredCancellation();
        $cancellation = $source->getCancellation();
        /** @var \ArrayObject<int, CancelledException> $seen */
        $seen = new \ArrayObject();
        $cancellation->subscribe(static function (CancelledException $e) use ($seen): void {
            $seen[] = $e;
        });
        $cancellation->subscribe(static function (CancelledException $e) use ($seen): void {
            $seen[] = $e;
        });
        self::assertFalse($source->isCancelled());
        self::assertFalse($cancellation->isRequested());
        $reason = new RuntimeException('why');
        $source->cancel($reason);
        self::assertTrue($source->isCancelled());
        self::assertTrue($cancellation->isRequested());
        self::assertCount(0, $seen, 'callbacks run from the loop, not inside cancel()');
        delay(0);
        self::assertCount(2, $seen);
        self::assertSame($seen[0], $seen[1], 'one exception for all');
        $first = $seen[0];
        self::assertInstanceOf(CancelledException::class, $first);
        self::assertSame($reason, $first->getPrevious());
        self::assertSame($first, $this->thrownBy(static fn() => $cancellation->throwIfRequested()));
    }

    public function testTheExceptionSaysWhatHappenedAndWhy(): void
    {
        $reason = new TimeoutException();
        $cancelled = new CancelledException($reason);

        self::assertSame(['The operation was cancelled', $reason], [$cancelled->getMessage(), $cancelled->getPrevious()]);
        self::assertSame('Operation timed out', $reason->getMessage());
        self::assertSame('Operation cancelled by signal', (new SignalException())->getMessage());
    }

    public function testCancellingTwiceKeepsTheFirstReason(): void
    {
        $source = new DeferredCancellation();
        $source->cancel(new RuntimeException('first'));
        $source->cancel(new RuntimeException('second'));
        self::assertSame('first', $this->thrownBy(static fn() => $source->getCancellation()->throwIfRequested())?->getPrevious()?->getMessage());
    }

    public function testASubscriptionAfterTheRequestIsQueuedAtOnce(): void
    {
        $source = new DeferredCancellation();
        $source->cancel();
        $called = 0;
        $source->getCancellation()->subscribe(static function () use (&$called): void {
            ++$called;
        });
        self::assertSame(0, $called);
        delay(0);
        self::assertSame(1, $called);
    }

    public function testUnsubscribedCallbacksAreNotCalled(): void
    {
        $source = new DeferredCancellation();
        $called = [];
        $first = $source->getCancellation()->subscribe(static function () use (&$called): void {
            $called[] = 'first';
        });
        $source->getCancellation()->subscribe(static function () use (&$called): void {
            $called[] = 'second';
        });
        $source->getCancellation()->unsubscribe($first);
        $source->cancel();
        delay(0);
        self::assertSame(['second'], $called);
    }

    public function testNothingIsThrownBeforeTheRequest(): void
    {
        $source = new DeferredCancellation();
        self::assertNull($this->thrownBy(static fn() => $source->getCancellation()->throwIfRequested()));
    }

    public function testDestroyingTheSourceRequestsCancellation(): void
    {
        $source = new DeferredCancellation();
        $cancellation = $source->getCancellation();
        unset($source);
        self::assertTrue($cancellation->isRequested(), 'nothing waits forever on a source that is gone');
    }

    public function testTheHandedOutCancellationCannotCancel(): void
    {
        $cancellation = (new DeferredCancellation())->getCancellation();
        self::assertFalse(method_exists($cancellation, 'cancel'));
    }

    public function testATimeoutFiresWithItsMessage(): void
    {
        $timeout = new TimeoutCancellation(0.01, 'too slow');
        self::assertFalse($timeout->isRequested());
        $error = $this->thrownBy(static fn() => delay(1, cancellation: $timeout));
        self::assertInstanceOf(CancelledException::class, $error);
        self::assertInstanceOf(TimeoutException::class, $error->getPrevious());
        self::assertSame('too slow', $error->getPrevious()->getMessage());
        self::assertTrue($timeout->isRequested());
    }

    public function testATimeoutDoesNotKeepTheLoopAliveAndGoesWithItsObject(): void
    {
        $before = $this->loopCallbacks(CallbackType::Delay);
        $timeout = new TimeoutCancellation(60);
        $during = $this->loopCallbacks(CallbackType::Delay);
        self::assertSame($before['unreferenced'] + 1, $during['unreferenced']);
        self::assertSame($before['referenced'], $during['referenced']);
        unset($timeout);
        self::assertSame($before, $this->loopCallbacks(CallbackType::Delay), 'its timer is cancelled with it');
    }

    public function testACompositeFiresWithTheFirstSourcesException(): void
    {
        $a = new DeferredCancellation();
        $b = new DeferredCancellation();
        $composite = new CompositeCancellation($a->getCancellation(), $b->getCancellation());
        $seen = null;
        $composite->subscribe(static function (CancelledException $e) use (&$seen): void {
            $seen = $e;
        });
        $b->cancel(new RuntimeException('b'));
        self::assertTrue($composite->isRequested(), 'asks its sources directly, before their callbacks run');
        self::assertSame('b', $this->thrownBy(static fn() => $composite->throwIfRequested())?->getPrevious()?->getMessage());
        delay(0);
        delay(0);
        self::assertInstanceOf(CancelledException::class, $seen);
        self::assertSame('b', $seen->getPrevious()?->getMessage());
        $a->cancel(new RuntimeException('a'));
        delay(0);
        self::assertSame('b', $this->thrownBy(static fn() => $composite->throwIfRequested())?->getPrevious()?->getMessage(), 'the first one wins');
    }

    public function testACompositeStopsListeningWhenOneFiresOrWhenDestroyed(): void
    {
        $spy = new SpyCancellation();
        $fired = new DeferredCancellation();
        $composite = new CompositeCancellation($spy, $fired->getCancellation());
        self::assertSame(1, $spy->subscribed());
        $fired->cancel();
        delay(0);
        delay(0);
        self::assertSame(0, $spy->subscribed(), 'one fired: the others are let go');

        $spy2 = new SpyCancellation();
        $composite = new CompositeCancellation($spy2);
        self::assertSame(1, $spy2->subscribed());
        unset($composite);
        self::assertSame(0, $spy2->subscribed(), 'destroyed: let go');
    }

    public function testACompositeOfNothingIsNeverRequested(): void
    {
        $composite = new CompositeCancellation();
        self::assertFalse($composite->isRequested());
        self::assertNull($this->thrownBy(static fn() => $composite->throwIfRequested()));
    }

    public function testNullCancellationIsNeverRequested(): void
    {
        $null = new NullCancellation();
        $id = $null->subscribe(static fn() => self::fail('never called'));
        $null->unsubscribe($id);
        self::assertFalse($null->isRequested());
        self::assertNull($this->thrownBy(static fn() => $null->throwIfRequested()));
    }

    public function testASignalRequestsCancellation(): void
    {
        Platform::requireSignals();
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('signals need pcntl');
        }
        $signal = new SignalCancellation(SIGUSR2, 'signalled');
        $pid = (int) getmypid();
        EventLoop::delay(0.01, static function () use ($pid): void {
            posix_kill($pid, SIGUSR2); // after the loop has set its handler
        });
        $error = $this->thrownBy(static fn() => delay(2, cancellation: $signal));
        self::assertInstanceOf(CancelledException::class, $error);
        self::assertInstanceOf(SignalException::class, $error->getPrevious());
        self::assertSame('signalled', $error->getPrevious()->getMessage());
        $before = $this->loopCallbacks(CallbackType::Signal);
        unset($signal);
        self::assertSame($before['unreferenced'] - 1, $this->loopCallbacks(CallbackType::Signal)['unreferenced'], 'its watcher goes with it');
    }

    /** @param Closure(): mixed $work */
    private function thrownBy(Closure $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }
}

/** A cancellation that counts its subscriptions. */
final class SpyCancellation implements Cancellation
{
    /** @var array<string, Closure(CancelledException): void> */
    private array $callbacks = [];

    private int $next = 0;

    public function subscribe(Closure $callback): string
    {
        $id = 's' . ++$this->next;
        $this->callbacks[$id] = $callback;

        return $id;
    }

    public function unsubscribe(string $id): void
    {
        unset($this->callbacks[$id]);
    }

    public function isRequested(): bool
    {
        return false;
    }

    public function throwIfRequested(): void {}

    public function subscribed(): int
    {
        return count($this->callbacks);
    }
}
