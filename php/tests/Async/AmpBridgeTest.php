<?php

declare(strict_types=1);

namespace Raphp\Tests\Async;

use Closure;
use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;
use Raphp\Async\Internal\AmpBridge;
use Raphp\Async\TimeoutCancellation;
use Raphp\Async\TimeoutException;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\Internal\MethodInvoker;
use Raphp\Rpc\RpcRequest;
use Raphp\Tests\Support\AsyncTestCase;
use RuntimeException;
use Throwable;

/**
 * The bridge to Amp while Amp packages remain (plan P10.2 to P10.12): Raphp's cancellations go into Amp unchanged, and
 * what Amp makes comes back as Raphp's.
 */
final class AmpBridgeTest extends AsyncTestCase
{
    public function testAmpWaitsOnARaphpCancellationAndThrowsRaphpsException(): void
    {
        $timeout = new TimeoutCancellation(0.01);
        $error = $this->thrownBy(static fn() => \Amp\delay(1, cancellation: $timeout));
        self::assertInstanceOf(CancelledException::class, $error, 'the exception Amp rethrows is the one Raphp gave');
        self::assertInstanceOf(TimeoutException::class, $error->getPrevious());
    }

    public function testRaphpsCancellationIsReturnedAsItIs(): void
    {
        $ours = (new DeferredCancellation())->getCancellation();
        self::assertSame($ours, AmpBridge::cancellation($ours));
        self::assertSame($ours, AmpBridge::optional($ours));
    }

    public function testAnAmpCancellationIsSeenAsRaphpsWithTheSameReason(): void
    {
        $amp = new \Amp\DeferredCancellation();
        $seen = AmpBridge::cancellation($amp->getCancellation());
        self::assertInstanceOf(\Raphp\Async\Cancellation::class, $seen);
        $caught = null;
        $id = $seen->subscribe(static function (CancelledException $e) use (&$caught): void {
            $caught = $e;
        });
        self::assertFalse($seen->isRequested());
        self::assertNull($this->thrownBy(static fn() => $seen->throwIfRequested()));
        $reason = new RuntimeException('amp side');
        $amp->cancel($reason);
        self::assertTrue($seen->isRequested());
        $thrown = $this->thrownBy(static fn() => $seen->throwIfRequested());
        self::assertInstanceOf(CancelledException::class, $thrown);
        self::assertSame($reason, $thrown->getPrevious());
        \Raphp\Async\delay(0);
        self::assertInstanceOf(CancelledException::class, $caught);
        self::assertSame($reason, $caught->getPrevious());
    }

    public function testUnsubscribingThroughTheBridgeReachesAmp(): void
    {
        $amp = new \Amp\DeferredCancellation();
        $seen = AmpBridge::cancellation($amp->getCancellation());
        $called = false;
        $id = $seen->subscribe(static function () use (&$called): void {
            $called = true;
        });
        $seen->unsubscribe($id);
        $amp->cancel();
        \Raphp\Async\delay(0);
        self::assertFalse($called);
    }

    public function testAnExceptionAmpMadeBecomesRaphpsWithItsReason(): void
    {
        $reason = new \Amp\TimeoutException('amp timeout');
        $converted = AmpBridge::exception(new \Amp\CancelledException($reason));
        self::assertInstanceOf(CancelledException::class, $converted);
        self::assertSame($reason, $converted->getPrevious());
        $ours = new CancelledException();
        self::assertSame($ours, AmpBridge::exception($ours));

        $thrown = $this->thrownBy(static fn() => AmpBridge::call(static fn() => throw new \Amp\CancelledException($reason)));
        self::assertInstanceOf(CancelledException::class, $thrown);
        self::assertSame($reason, $thrown->getPrevious());
        self::assertSame(42, AmpBridge::call(static fn() => 42));
    }

    public function testAnRpcMethodDeclaringAmpsTypeStillGetsTheCancellation(): void
    {
        $handler = new class {
            public ?object $got = null;

            #[RpcMethod('amp.typed')]
            public function typed(\Amp\Cancellation $cancellation): string
            {
                $this->got = $cancellation;

                return 'ok';
            }
        };
        $invoker = MethodInvoker::create($handler, new \ReflectionMethod($handler, 'typed'));
        $cancellation = (new DeferredCancellation())->getCancellation();
        self::assertSame('ok', $invoker(new RpcRequest('amp.typed', []), $cancellation));
        self::assertSame($cancellation, $handler->got);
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
