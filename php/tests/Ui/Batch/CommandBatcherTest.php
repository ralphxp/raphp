<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Batch;

use function Raphp\Async\delay;

use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Batch\InvalidBatchException;
use Raphp\Ui\Batch\SentCommand;
use Raphp\Ui\Ffi\ShimClosedException;
use Raphp\Ui\Ffi\ShimException;
use Revolt\EventLoop;

/**
 * The command batcher (plan P4.3): one batch per loop turn, groups never split, order kept, the shim's limits, and
 * every sent command traceable from an error's batch and index.
 */
final class CommandBatcherTest extends AsyncTestCase
{
    /** The largest batch id the protocol allows: the worst case for the batch's size. */
    private const int LARGEST_ID = 9_007_199_254_740_991;

    public function testGroupsQueuedInOneLoopTurnGoOutAsOneBatchAtItsEnd(): void
    {
        $sink = new RecordingSink();
        $batcher = new CommandBatcher($sink);

        $batcher->queue([self::set(1), self::set(2)], 'render');
        $batcher->queue([self::set(3)], 'focus');
        self::assertSame([], $sink->batches, 'nothing is sent while the turn is still running');
        self::assertSame(3, $batcher->pending());

        delay(0);

        self::assertSame([[self::set(1), self::set(2), self::set(3)]], $sink->batches);
        self::assertSame(0, $batcher->pending());
    }

    public function testGroupsQueuedInDifferentTurnsGoOutAsDifferentBatchesInOrder(): void
    {
        $sink = new RecordingSink();
        $batcher = new CommandBatcher($sink);

        $batcher->queue([self::set(1)]);
        delay(0);
        $batcher->queue([self::set(2)]);
        delay(0);

        self::assertSame([[self::set(1)], [self::set(2)]], $sink->batches);
    }

    public function testAnEmptyGroupSendsNothingAndSchedulesNothing(): void
    {
        $sink = new RecordingSink();
        $batcher = new CommandBatcher($sink);

        $batcher->queue([]);
        delay(0);

        self::assertSame([], $sink->batches);
        self::assertSame([], $batcher->flush());
    }

    public function testFlushSendsAtOnceAndTheTurnsEndSendsNothingMore(): void
    {
        $sink = new RecordingSink();
        $batcher = new CommandBatcher($sink);

        $batcher->queue([self::set(1)]);
        $ids = $batcher->flush();
        self::assertSame([[self::set(1)]], $sink->batches);
        self::assertSame([1], $ids);

        delay(0);
        self::assertCount(1, $sink->batches, 'no second, empty batch');
    }

    public function testAQueueAfterAFlushIsScheduledAgain(): void
    {
        $sink = new RecordingSink();
        $batcher = new CommandBatcher($sink);

        $batcher->queue([self::set(1)]);
        $batcher->flush();
        $batcher->queue([self::set(2)]);
        delay(0);

        self::assertSame([[self::set(1)], [self::set(2)]], $sink->batches);
    }

    public function testOneCallbackIsScheduledPerTurnAndAFlushLeavesNoneBehind(): void
    {
        $batcher = new CommandBatcher(new RecordingSink());
        $before = count(EventLoop::getIdentifiers());

        $batcher->queue([self::set(1)]);
        $batcher->queue([self::set(2)]);
        self::assertCount($before + 1, EventLoop::getIdentifiers(), 'two groups, one callback');

        $batcher->flush();
        self::assertCount($before, EventLoop::getIdentifiers(), 'nothing left to run at the end of the turn');
    }

    public function testSlashesAreMeasuredAsTheShimReceivesThemUnescaped(): void
    {
        $paths = [self::text(1, '/home/ada/projects/raphp/docs/a/b/c/d/e/f/g/h')];
        $size = self::batchBytes([$paths]);

        $sink = new RecordingSink(firstId: self::LARGEST_ID);
        $batcher = new CommandBatcher($sink, maxBytes: $size);
        $batcher->queue($paths, 'paths');
        $batcher->flush();

        self::assertCount(1, $sink->batches, 'a group with slashes that fits exactly is not refused');
    }

    public function testWhenTheCommandLimitIsReachedTheNextBatchCarriesOnAtAGroupBoundary(): void
    {
        $sink = new RecordingSink();
        $batcher = new CommandBatcher($sink, maxCommands: 5);

        $batcher->queue([self::set(1), self::set(2), self::set(3)], 'a');
        $batcher->queue([self::set(4), self::set(5)], 'b');
        $batcher->queue([self::set(6)], 'c');
        $batcher->queue([self::set(7), self::set(8), self::set(9), self::set(10), self::set(11)], 'd');
        $ids = $batcher->flush();

        self::assertSame([
            [self::set(1), self::set(2), self::set(3), self::set(4), self::set(5)],
            [self::set(6)],
            [self::set(7), self::set(8), self::set(9), self::set(10), self::set(11)],
        ], $sink->batches, 'exactly at the limit fits; a group is never split');
        self::assertSame([1, 2, 3], $ids);
    }

    public function testAGroupOverTheCommandLimitIsRefusedWhenQueued(): void
    {
        $batcher = new CommandBatcher(new RecordingSink(), maxCommands: 2);

        $this->assertRefused(
            static fn() => $batcher->queue([self::set(1), self::set(2), self::set(3)], 'window 1 render'),
            'window 1 render: 3 commands, more than the 2 a batch may hold',
        );
        self::assertSame(0, $batcher->pending());
    }

    public function testTheByteLimitIsExactForTheLargestBatchId(): void
    {
        $one = [self::text(1, 'x')];
        $size = self::batchBytes([$one]);

        // A group that makes a batch of exactly the limit is accepted, and the batch really is that size.
        $sink = new RecordingSink(firstId: self::LARGEST_ID);
        $exact = new CommandBatcher($sink, maxBytes: $size);
        $exact->queue($one);
        $exact->flush();
        self::assertSame($size, strlen((string) json_encode(['batch' => self::LARGEST_ID, 'commands' => $sink->batches[0]], JSON_UNESCAPED_SLASHES)));

        // One byte less and it is refused.
        $tight = new CommandBatcher(new RecordingSink(), maxBytes: $size - 1);
        $this->assertRefused(static fn() => $tight->queue($one, 'big'), "big: {$size} bytes of JSON, more than the " . ($size - 1) . ' a batch may hold');
    }

    public function testGroupsArePackedByBytesWithTheCommaBetweenThemCounted(): void
    {
        $a = [self::text(1, 'aaaa')];
        $b = [self::text(2, 'bbbb')];
        $together = self::batchBytes([$a, $b]);

        $sink = new RecordingSink(firstId: self::LARGEST_ID);
        $fits = new CommandBatcher($sink, maxBytes: $together);
        $fits->queue($a);
        $fits->queue($b);
        $fits->flush();
        self::assertCount(1, $sink->batches, 'both fit exactly');

        $sink = new RecordingSink(firstId: self::LARGEST_ID);
        $split = new CommandBatcher($sink, maxBytes: $together - 1);
        $split->queue($a);
        $split->queue($b);
        $split->flush();
        self::assertSame([$a, $b], $sink->batches, 'one byte short: two batches');
    }

    public function testAGroupThatCannotBeEncodedIsRefusedWhenQueued(): void
    {
        $batcher = new CommandBatcher(new RecordingSink());

        $this->assertRefused(static fn() => $batcher->queue([self::text(1, "caf\xC3")], 'status'), 'status: the commands cannot be encoded as JSON: Malformed UTF-8');
        $this->assertRefused(static fn() => $batcher->queue([self::text(1, "caf\xC3")]), 'a group of commands: the commands cannot be encoded');
    }

    public function testAnErrorsBatchAndIndexLeadBackToTheCommandAndItsOrigin(): void
    {
        $batcher = new CommandBatcher(new RecordingSink(firstId: 7));

        $batcher->queue([self::set(1), self::set(2)], 'window 1 render');
        $batcher->queue([self::set(3)], 'focus');
        $batcher->queue([self::set(4)]);
        [$batch] = $batcher->flush();

        self::assertSame(7, $batch);
        self::assertEquals(new SentCommand(7, 0, self::set(1), 'window 1 render'), $batcher->sent(7, 0));
        self::assertEquals(new SentCommand(7, 1, self::set(2), 'window 1 render'), $batcher->sent(7, 1));
        self::assertEquals(new SentCommand(7, 2, self::set(3), 'focus'), $batcher->sent(7, 2));
        self::assertEquals(new SentCommand(7, 3, self::set(4), ''), $batcher->sent(7, 3));
        self::assertNull($batcher->sent(7, 4), 'past the end');
        self::assertNull($batcher->sent(7, -1));
        self::assertNull($batcher->sent(8, 0), 'not sent');
    }

    public function testASettledBatchIsForgotten(): void
    {
        $batcher = new CommandBatcher(new RecordingSink());
        $batcher->queue([self::set(1)]);
        $batcher->flush();
        $batcher->queue([self::set(2)]);
        $batcher->flush();

        $batcher->settled(1);

        self::assertNull($batcher->sent(1, 0));
        self::assertNotNull($batcher->sent(2, 0));
        self::assertSame(1, $batcher->unsettled());
    }

    public function testOnlyTheNewestUnsettledBatchesAreRemembered(): void
    {
        $batcher = new CommandBatcher(new RecordingSink(), remember: 3);
        for ($i = 1; $i <= 5; ++$i) {
            $batcher->queue([self::set($i)]);
            $batcher->flush();
        }

        self::assertSame(3, $batcher->unsettled());
        self::assertNull($batcher->sent(2, 0));
        self::assertNotNull($batcher->sent(3, 0));
        self::assertNotNull($batcher->sent(5, 0));
    }

    public function testWhenSendingFailsTheGroupsNotYetSentStayQueued(): void
    {
        $sink = new RecordingSink(failOn: 2);
        $batcher = new CommandBatcher($sink, maxCommands: 1);
        $batcher->queue([self::set(1)]);
        $batcher->queue([self::set(2)]);
        $batcher->queue([self::set(3)]);

        try {
            $batcher->flush();
            self::fail('expected the sink to fail');
        } catch (ShimClosedException) {
        }
        self::assertSame([[self::set(1)]], $sink->batches);
        self::assertSame(2, $batcher->pending(), 'the failed group and the one after it wait');

        $sink->failOn = null;
        $batcher->flush();
        self::assertSame([[self::set(1)], [self::set(2)], [self::set(3)]], $sink->batches);
    }

    public function testAFailureAtTheTurnsEndReachesTheLoopsErrorHandler(): void
    {
        $batcher = new CommandBatcher(new RecordingSink(failOn: 1));

        $batcher->queue([self::set(1)]);
        delay(0);

        self::assertCount(1, $this->loopErrors);
        self::assertInstanceOf(ShimClosedException::class, $this->loopErrors[0], 'a shim that takes no commands is not hidden (D47)');
        $this->loopErrors = [];
    }

    public function testAFailureAtTheTurnsEndGoesToTheOwnerWhenThereIsOne(): void
    {
        $heard = [];
        $batcher = new CommandBatcher(new RecordingSink(failOn: 1), onFailure: static function (ShimException $failure) use (&$heard): void {
            $heard[] = $failure;
        });

        $batcher->queue([self::set(1)]);
        delay(0);

        self::assertCount(1, $heard);
        self::assertInstanceOf(ShimClosedException::class, $heard[0]);
        self::assertSame([], $this->loopErrors, 'not also thrown into the loop');
    }

    public function testAnExplicitFlushStillThrowsToItsCallerEvenWithAnOwner(): void
    {
        $heard = 0;
        $batcher = new CommandBatcher(new RecordingSink(failOn: 1), onFailure: static function () use (&$heard): void {
            ++$heard;
        });
        $batcher->queue([self::set(1)]);

        try {
            $batcher->flush();
            self::fail('expected the failure');
        } catch (ShimClosedException) {
        }
        self::assertSame(0, $heard, 'the caller of flush() hears of it, not the owner');
    }

    public function testLimitsTooSmallToSendAnythingAreRefused(): void
    {
        foreach ([[0, 1000, 1], [10, 40, 1], [10, 1000, 0]] as [$commands, $bytes, $remember]) {
            try {
                new CommandBatcher(new RecordingSink(), $commands, $bytes, $remember);
                self::fail("expected a refusal of {$commands}, {$bytes}, {$remember}");
            } catch (\InvalidArgumentException $refusal) {
                self::assertStringStartsWith('a batch must hold at least one command', $refusal->getMessage());
            }
        }
        self::assertSame(0, new CommandBatcher(new RecordingSink(), 1, 41, 1)->pending(), 'the smallest limits that can send something');
    }

    /** @return array<string, mixed> */
    private static function set(int $id): array
    {
        return ['op' => 'widget.set', 'id' => $id, 'props' => ['grow' => 1]];
    }

    /** @return array<string, mixed> */
    private static function text(int $id, string $text): array
    {
        return ['op' => 'widget.set', 'id' => $id, 'props' => ['text' => $text]];
    }

    /**
     * The size of the batch the groups make together, sent with the largest id, as the shim measures it.
     *
     * @param list<list<array<string, mixed>>> $groups
     */
    private static function batchBytes(array $groups): int
    {
        return strlen((string) json_encode(['batch' => self::LARGEST_ID, 'commands' => array_merge(...$groups)], JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param \Closure(): mixed $action
     * @param non-empty-string $message
     */
    private function assertRefused(\Closure $action, string $message): void
    {
        try {
            $action();
            self::fail("expected a refusal: {$message}");
        } catch (InvalidBatchException $refusal) {
            self::assertStringStartsWith($message, $refusal->getMessage());
        }
    }
}
