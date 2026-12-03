<?php

declare(strict_types=1);

namespace Raphp\Tests\Async;

use PHPUnit\Framework\Attributes\Group;

use function Raphp\Async\async;

use Raphp\Async\DeferredCancellation;
use Raphp\Async\DeferredFuture;
use Raphp\Async\TimeoutCancellation;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * 100,000 futures and cancellations made, awaited and dropped: memory stays flat (plan P10.2's done-when). Each
 * round's growth is measured after the garbage collector, so only what is really kept counts.
 */
#[Group('slow')]
final class FutureLeakTest extends AsyncTestCase
{
    public function testAHundredThousandFuturesLeaveMemoryFlat(): void
    {
        $round = static function (): void {
            for ($i = 0; $i < 10_000; ++$i) {
                $cancel = new DeferredCancellation();
                $timeout = new TimeoutCancellation(60);
                async(static fn(): int => $i)->map(static fn(int $v): int => $v + 1)->await($cancel->getCancellation());
                $deferred = new DeferredFuture();
                $deferred->complete($i);
                $deferred->getFuture()->await($timeout);
            }
        };
        $round(); // warm-up: the loop's and the allocator's first growth
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($r = 0; $r < 10; ++$r) {
            $round();
        }
        gc_collect_cycles();
        $grown = memory_get_usage() - $before;
        self::assertLessThan(256 * 1024, $grown, "100,000 futures kept {$grown} bytes");
        self::assertSame([], $this->loopErrors);
    }
}
