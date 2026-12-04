<?php

declare(strict_types=1);

namespace Raphp\Tests\Async;

use Error;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;
use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Async\Future;
use Raphp\Async\UnhandledFutureError;
use Raphp\Tests\Support\AsyncTestCase;
use Revolt\EventLoop;
use RuntimeException;
use Throwable;
use TypeError;

/** `Raphp\Async\Future`, `DeferredFuture` and `async()` (plan P10.2). */
final class FutureTest extends AsyncTestCase
{
    public function testAsyncStartsOnTheNextTickAndGivesItsValue(): void
    {
        /** @var \ArrayObject<int, bool> $ran */
        $ran = new \ArrayObject();
        // @phpstan-ignore argument.type (the arguments are forwarded: that is what this checks)
        $future = async(static function (int $a, int $b) use ($ran): int {
            $ran[] = true;

            return $a + $b;
        }, 2, 3);
        self::assertCount(0, $ran, 'not run inside async()');
        self::assertFalse($future->isComplete());
        self::assertSame(5, $future->await());
        self::assertCount(1, $ran);
        self::assertTrue($future->isComplete());
    }

    public function testAsyncGivesTheErrorTheWorkThrew(): void
    {
        $future = async(static fn() => throw new RuntimeException('broken'));
        $error = $this->thrownBy(static fn() => $future->await());
        self::assertInstanceOf(RuntimeException::class, $error);
        self::assertSame('broken', $error->getMessage());
    }

    public function testAwaitPassesThroughTheLoopEvenWhenComplete(): void
    {
        $order = [];
        EventLoop::queue(static function () use (&$order): void {
            $order[] = 'queued';
        });
        $order[] = Future::complete('awaited')->await();
        self::assertSame(['queued', 'awaited'], $order, 'an await is a point where other work runs');
    }

    public function testCompleteAndErrorMakeFinishedFutures(): void
    {
        self::assertTrue(Future::complete(1)->isComplete());
        $failed = Future::error(new RuntimeException('no'));
        self::assertTrue($failed->isComplete());
        self::assertSame('no', $this->thrownBy(static fn() => $failed->await())?->getMessage());
    }

    public function testADeferredFutureCompletesOnceOnly(): void
    {
        $deferred = new DeferredFuture();
        $future = $deferred->getFuture();
        self::assertSame($future, $deferred->getFuture());
        self::assertFalse($deferred->isComplete());
        $deferred->complete('first');
        self::assertTrue($deferred->isComplete());
        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => $deferred->complete('second')));
        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => $deferred->error(new RuntimeException())));
        self::assertSame('first', $future->await());
    }

    public function testAFutureCannotCompleteWithAFuture(): void
    {
        $deferred = new DeferredFuture();
        $error = $this->thrownBy(static fn() => $deferred->complete(Future::complete(1)));
        self::assertInstanceOf(Error::class, $error);
        self::assertFalse($deferred->isComplete());
    }

    public function testCallbacksRunFromTheLoopNotInsideComplete(): void
    {
        /** @var DeferredFuture<int> $deferred */
        $deferred = new DeferredFuture();
        $seen = [];
        $mapped = $deferred->getFuture()->map(static function (int $value) use (&$seen): int {
            $seen[] = $value;

            return $value * 10;
        });
        $deferred->complete(4);
        self::assertSame([], $seen, 'complete() does not re-enter its caller');
        self::assertSame(40, $mapped->await());
        self::assertSame([4], $seen);
    }

    public function testMapCatchAndFinally(): void
    {
        self::assertSame(6, Future::complete(3)->map(static fn(int $v) => $v * 2)->await());
        $failed = Future::error(new RuntimeException('x'));
        self::assertSame('x', $this->thrownBy(static fn() => $failed->map(static fn() => 1)->await())?->getMessage(), 'map passes a failure through');
        self::assertSame('map broke', $this->thrownBy(static fn() => Future::complete(1)->map(static fn() => throw new RuntimeException('map broke'))->await())?->getMessage());

        self::assertSame('caught x', Future::error(new RuntimeException('x'))->catch(static fn(Throwable $e) => 'caught ' . $e->getMessage())->await());
        self::assertSame(7, Future::complete(7)->catch(static fn() => 0)->await(), 'catch passes a value through');
        self::assertSame('catch broke', $this->thrownBy(static fn() => Future::error(new RuntimeException('x'))->catch(static fn() => throw new RuntimeException('catch broke'))->await())?->getMessage());

        /** @var \ArrayObject<int, string> $ran */
        $ran = new \ArrayObject();
        self::assertSame(8, Future::complete(8)->finally(static function () use ($ran): void {
            $ran[] = 'value';
        })->await());
        self::assertSame('y', $this->thrownBy(static fn() => Future::error(new RuntimeException('y'))->finally(static function () use ($ran): void {
            $ran[] = 'error';
        })->await())?->getMessage());
        self::assertSame(['value', 'error'], $ran->getArrayCopy());
        self::assertSame('finally broke', $this->thrownBy(static fn() => Future::complete(1)->finally(static fn() => throw new RuntimeException('finally broke'))->await())?->getMessage());
    }

    public function testAFailureNobodyLooksAtReachesTheLoop(): void
    {
        (static function (): void {
            Future::error(new RuntimeException('lost'));
        })();
        delay(0);
        self::assertCount(1, $this->loopErrors);
        self::assertInstanceOf(UnhandledFutureError::class, $this->loopErrors[0]);
        self::assertSame('lost', $this->loopErrors[0]->getPrevious()?->getMessage());
        self::assertStringContainsString('ignore()', $this->loopErrors[0]->getMessage());
    }

    public function testIgnoredAwaitedOrSubscribedFailuresStayQuiet(): void
    {
        (static function (): void {
            Future::error(new RuntimeException('ignored'))->ignore();
            Future::error(new RuntimeException('mapped'))->map(static fn() => 1)->ignore();
            $awaited = Future::error(new RuntimeException('awaited'));
            try {
                $awaited->await();
            } catch (RuntimeException) {
            }
            Future::complete(1); // a value lost is no failure
        })();
        delay(0);
        self::assertSame([], $this->loopErrors);
    }

    public function testCancellingAnAwaitLeavesTheWorkRunning(): void
    {
        $deferred = new DeferredFuture();
        $cancel = new DeferredCancellation();
        EventLoop::queue(static fn() => $cancel->cancel(new RuntimeException('enough')));
        $error = $this->thrownBy(static fn() => $deferred->getFuture()->await($cancel->getCancellation()));
        self::assertInstanceOf(CancelledException::class, $error);
        self::assertSame('enough', $error->getPrevious()?->getMessage());
        self::assertFalse($deferred->isComplete());
        $deferred->complete('later');
        self::assertSame('later', $deferred->getFuture()->await(), 'the future can still be awaited');
    }

    public function testACancellationAfterTheValueChangesNothing(): void
    {
        $cancel = new DeferredCancellation();
        $future = Future::complete('value');
        $result = $future->await($cancel->getCancellation());
        $cancel->cancel();
        delay(0);
        self::assertSame('value', $result);
        self::assertSame([], $this->loopErrors);
    }

    public function testACancellationRequestedWhileTheResultIsOnItsWayLosesToIt(): void
    {
        $deferred = new DeferredFuture();
        $cancel = new DeferredCancellation();
        EventLoop::queue(static function () use ($deferred, $cancel): void {
            $deferred->complete('won'); // queues the awaiting callback first
            $cancel->cancel();           // then the cancellation's
        });
        self::assertSame('won', $deferred->getFuture()->await($cancel->getCancellation()));
    }

    public function testIterateGivesFuturesInTheOrderTheyComplete(): void
    {
        $futures = [
            'slow' => async(static function (): string {
                delay(0.03);

                return 'slow';
            }),
            'fast' => async(static fn() => 'fast'),
            'mid' => async(static function (): string {
                delay(0.01);

                return 'mid';
            }),
        ];
        $order = [];
        foreach (Future::iterate($futures) as $key => $future) {
            $order[$key] = $future->await();
        }
        self::assertSame(['fast' => 'fast', 'mid' => 'mid', 'slow' => 'slow'], $order);
    }

    public function testIterateReadsAGenerator(): void
    {
        $generator = (static function (): \Generator {
            yield 'a' => Future::complete(1);
            yield 'b' => Future::complete(2);
        })();
        $keys = [];
        foreach (Future::iterate($generator) as $key => $future) {
            $keys[] = $key;
            $future->await();
        }
        self::assertSame(['a', 'b'], $keys);
    }

    public function testIterateRefusesWhatIsNotAFutureBeforeSubscribing(): void
    {
        $failed = Future::error(new RuntimeException('not looked at'));
        $error = $this->thrownBy(static function () use ($failed): void {
            $mixed = [$failed, 'nope'];
            foreach (Future::iterate($mixed) as $_) { // @phpstan-ignore argument.type (the refusal is what this checks)
            }
        });
        self::assertInstanceOf(TypeError::class, $error);
        self::assertStringContainsString('string', $error->getMessage());
        unset($failed);
        delay(0);
        self::assertCount(1, $this->loopErrors, 'the refusal subscribed to nothing, so the failure is still unhandled');
    }

    public function testIterateWaitingCanBeCancelled(): void
    {
        $never = new DeferredFuture();
        $cancel = new DeferredCancellation();
        EventLoop::delay(0.01, static fn() => $cancel->cancel());
        $error = $this->thrownBy(static function () use ($never, $cancel): void {
            foreach (Future::iterate([Future::complete(1), $never->getFuture()], $cancel->getCancellation()) as $future) {
                $future->await();
            }
        });
        self::assertInstanceOf(CancelledException::class, $error);
    }

    public function testIterateStillGivesWhatHasArrivedAfterACancellation(): void
    {
        $cancel = new DeferredCancellation();
        $cancel->cancel();
        $seen = [];
        $error = $this->thrownBy(static function () use ($cancel, &$seen): void {
            foreach (Future::iterate(['done' => Future::complete(1), 'never' => (new DeferredFuture())->getFuture()], $cancel->getCancellation()) as $key => $future) {
                $seen[] = $key;
            }
        });
        self::assertSame(['done'], $seen);
        self::assertInstanceOf(CancelledException::class, $error);
    }

    public function testACancellationThatArrivesBetweenTwoItemsIsKept(): void
    {
        $cancel = new DeferredCancellation();
        $cancel->cancel();
        /** @var DeferredFuture<int> $later */
        $later = new DeferredFuture();
        // A fallback: if the cancellation were lost, the second future completes and the loop ends without an error.
        EventLoop::delay(0.5, static fn() => $later->complete(2));
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject();
        $error = $this->thrownBy(static function () use ($cancel, $later, $seen): void {
            foreach (Future::iterate(['done' => Future::complete(1), 'later' => $later->getFuture()], $cancel->getCancellation()) as $key => $future) {
                $seen[] = $key;
                delay(0); // busy between items: the cancellation's callback runs while nobody waits
            }
        });
        self::assertSame(['done'], $seen->getArrayCopy());
        self::assertInstanceOf(CancelledException::class, $error);
    }

    public function testIterateOfNothingEndsAtOnce(): void
    {
        /** @var list<Future<int>> $none */
        $none = [];
        self::assertSame([], iterator_to_array(Future::iterate($none)));
    }

    public function testAThousandAwaitsInterleave(): void
    {
        $futures = [];
        for ($i = 0; $i < 1000; ++$i) {
            $futures[] = async(static function () use ($i): int {
                delay(0);

                return $i;
            });
        }
        $sum = 0;
        foreach ($futures as $future) {
            $sum += $future->await();
        }
        self::assertSame(499500, $sum);
    }

    /** @param \Closure(): mixed $work */
    private function thrownBy(\Closure $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }
}
