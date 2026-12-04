<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Internal;

use LogicException;
use PHPUnit\Framework\TestCase;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Internal\KeyedLocks;
use Raphp\Http\Internal\SessionState;
use Raphp\Http\MemorySessionStorage;

final class SessionStateTest extends TestCase
{
    public function testLocksAreTakenInTurnFirstComeFirstServed(): void
    {
        $locks = new KeyedLocks();
        $order = [];
        $futures = [];
        foreach (['a', 'b', 'c'] as $name) {
            $futures[] = async(static function () use ($locks, $name, &$order): void {
                $release = $locks->acquire('k');
                $order[] = "{$name} in";
                delay(0.01);
                $order[] = "{$name} out";
                $release();
                $release(); // a second release does nothing
            });
        }
        $other = async(static function () use ($locks, &$order): void {
            $release = $locks->acquire('other'); // another key does not wait
            $order[] = 'other';
            $release();
        });
        foreach ([...$futures, $other] as $future) {
            $future->await();
        }

        self::assertSame(['a in', 'other', 'a out', 'b in', 'b out', 'c in', 'c out'], $order);
        self::assertFalse($locks->isHeld('k'));
    }

    public function testIdsAre48Base64UrlCharactersAndOthersAreNotLookedUp(): void
    {
        $id = SessionState::newId();
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{48}\z/', $id);
        self::assertNotSame($id, SessionState::newId());

        $storage = new MemorySessionStorage();
        $storage->write($id, ['x' => 1]);
        $state = new SessionState(new KeyedLocks(), $storage, $id);
        $state->lock();
        self::assertSame(['x' => 1], $state->getData());
        $state->unlockAll();

        foreach ([substr($id, 1), $id . 'A', str_replace($id[0], '+', $id), "{$id}\n"] as $bad) {
            self::assertNull((new SessionState(new KeyedLocks(), $storage, $bad))->getId());
        }
    }

    public function testRegenerateMovesTheValuesAndLetsTheOldIdGo(): void
    {
        $locks = new KeyedLocks();
        $storage = new MemorySessionStorage();
        $state = new SessionState($locks, $storage, null);
        $state->lock();
        $state->set('user', 7);
        $state->commit();
        $old = (string) $state->getId();

        $state->lock();
        $state->regenerate();
        $new = (string) $state->getId();

        self::assertNotSame($old, $new);
        self::assertFalse($locks->isHeld($old));
        self::assertTrue($locks->isHeld($new));
        self::assertSame([], $storage->read($old));
        self::assertSame(['user' => 7], $storage->read($new));
        $state->commit();
        self::assertFalse($locks->isHeld($new));
    }

    public function testCommittingNothingDeletesTheSessionAndItsId(): void
    {
        $storage = new MemorySessionStorage();
        $state = new SessionState(new KeyedLocks(), $storage, null);
        $state->lock();
        $state->set('a', 1);
        $state->unset('a');
        $state->commit();

        self::assertNull($state->getId());
        self::assertFalse($state->isLocked());
        self::assertCount(0, $storage);
    }

    public function testLockingTwiceDoesNotWaitForItself(): void
    {
        $state = new SessionState(new KeyedLocks(), new MemorySessionStorage(), SessionState::newId());

        async(static function () use ($state): void {
            $state->lock();
            $state->lock();
        })->await(new TimeoutCancellation(1.0));

        self::assertTrue($state->isLocked());
    }

    public function testChangesNeedTheLock(): void
    {
        $state = new SessionState(new KeyedLocks(), new MemorySessionStorage(), null);

        foreach ([static fn() => $state->set('a', 1), static fn() => $state->unset('a'), $state->commit(...), $state->destroy(...), $state->regenerate(...)] as $call) {
            try {
                $call();
                self::fail('changed without the lock');
            } catch (LogicException $error) {
                self::assertSame('the session is not locked', $error->getMessage());
            }
        }
    }
}
