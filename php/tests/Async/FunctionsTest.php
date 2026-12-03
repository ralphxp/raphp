<?php

declare(strict_types=1);

namespace Raphp\Tests\Async;

use Closure;

use function Raphp\Async\async;
use function Raphp\Async\await;
use function Raphp\Async\awaitAll;
use function Raphp\Async\awaitAny;
use function Raphp\Async\awaitAnyN;
use function Raphp\Async\awaitFirst;

use Raphp\Async\CancelledException;
use Raphp\Async\CompositeException;
use Raphp\Async\CompositeLengthException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Async\Future;
use Raphp\Tests\Support\AsyncTestCase;
use Revolt\EventLoop;
use Revolt\EventLoop\CallbackType;
use RuntimeException;
use Throwable;
use ValueError;

/** `delay()` and the await family of `Raphp\Async` (plan P10.2). */
final class FunctionsTest extends AsyncTestCase
{
    public function testDelayWaitsAndLetsOtherWorkRun(): void
    {
        $ticked = false;
        EventLoop::queue(static function () use (&$ticked): void {
            $ticked = true;
        });
        $start = hrtime(true);
        delay(0.02);
        self::assertGreaterThanOrEqual(0.019, (hrtime(true) - $start) / 1e9);
        self::assertTrue($ticked);
    }

    public function testDelayCanBeCancelledAndLeavesNoTimer(): void
    {
        $before = $this->loopCallbacks(CallbackType::Delay);
        $cancel = new DeferredCancellation();
        EventLoop::queue(static fn() => $cancel->cancel());
        self::assertInstanceOf(CancelledException::class, $this->thrownBy(static fn() => delay(5, cancellation: $cancel->getCancellation())));
        self::assertSame($before, $this->loopCallbacks(CallbackType::Delay));
    }

    public function testAnUnreferencedDelayDoesNotKeepTheLoopAlive(): void
    {
        $info = null;
        $future = async(static function (): void {
            delay(0.01, false);
        });
        EventLoop::queue(function () use (&$info): void {
            $info = $this->loopCallbacks(CallbackType::Delay);
        });
        $future->await();
        self::assertIsArray($info);
        self::assertGreaterThanOrEqual(1, $info['unreferenced']);
    }

    public function testAwaitGivesEveryValueUnderItsKey(): void
    {
        self::assertSame(['a' => 1, 'b' => 2], await(['a' => async(static fn() => 1), 'b' => async(static fn() => 2)]));
    }

    public function testAwaitThrowsTheFirstFailureByCompletion(): void
    {
        $futures = [
            async(static function (): never {
                delay(0.02);

                throw new RuntimeException('late');
            }),
            async(static fn() => throw new RuntimeException('early')),
        ];
        self::assertSame('early', $this->thrownBy(static fn() => await($futures))?->getMessage());
    }

    public function testAwaitAllKeepsFailuresAndValuesApart(): void
    {
        [$errors, $values] = awaitAll(['ok' => Future::complete(1), 'bad' => Future::error(new RuntimeException('no'))]);
        self::assertSame(['ok' => 1], $values);
        self::assertSame(['bad'], array_keys($errors));
        self::assertSame('no', $errors['bad']->getMessage());
    }

    public function testAwaitFirstTakesTheFirstToComplete(): void
    {
        $slow = async(static function (): string {
            delay(0.02);

            return 'slow';
        });
        self::assertSame('fast', awaitFirst([$slow, async(static fn() => 'fast')]));
        self::assertSame('first failure', $this->thrownBy(static fn() => awaitFirst([Future::error(new RuntimeException('first failure'))]))?->getMessage());
        /** @var list<Future<int>> $none */
        $none = [];
        self::assertInstanceOf(CompositeLengthException::class, $this->thrownBy(static fn() => awaitFirst($none)));
    }

    public function testAwaitAnySkipsFailures(): void
    {
        self::assertSame('ok', awaitAny([Future::error(new RuntimeException('no')), async(static function (): string {
            delay(0.01);

            return 'ok';
        })]));
    }

    public function testAwaitAnyThrowsEveryReasonWhenAllFail(): void
    {
        $error = $this->thrownBy(static fn() => awaitAny(['x' => Future::error(new RuntimeException('one')), 'y' => Future::error(new RuntimeException('two'))]));
        self::assertInstanceOf(CompositeException::class, $error);
        self::assertSame(['x', 'y'], array_keys($error->getReasons()));
        self::assertStringContainsString('one', $error->getMessage());
        self::assertStringContainsString('two', $error->getMessage());
    }

    public function testAwaitAnyNStopsAtItsCount(): void
    {
        $never = (new \Raphp\Async\DeferredFuture())->getFuture();
        $values = awaitAnyN(2, ['a' => Future::complete(1), 'n' => $never, 'b' => Future::error(new RuntimeException()), 'c' => Future::complete(3)]);
        self::assertSame(['a' => 1, 'c' => 3], $values);
    }

    public function testAwaitAnyNRefusesTooFewOrAZeroCount(): void
    {
        self::assertInstanceOf(CompositeLengthException::class, $this->thrownBy(static fn() => awaitAnyN(3, [Future::complete(1), Future::complete(2)])));
        $zero = (int) '0'; // a count PHPStan cannot see, as from a caller outside its view
        self::assertInstanceOf(ValueError::class, $this->thrownBy(static fn() => awaitAnyN($zero, [Future::complete(1)]))); // @phpstan-ignore argument.type
        self::assertInstanceOf(CompositeException::class, $this->thrownBy(static fn() => awaitAnyN(2, [Future::complete(1), Future::error(new RuntimeException())])), 'enough futures, too few successes');
    }

    public function testTheAwaitFamilyCanBeCancelled(): void
    {
        $never = (new \Raphp\Async\DeferredFuture())->getFuture();
        $cancel = new DeferredCancellation();
        EventLoop::delay(0.01, static fn() => $cancel->cancel());
        self::assertInstanceOf(CancelledException::class, $this->thrownBy(static fn() => await([$never], $cancel->getCancellation())));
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
