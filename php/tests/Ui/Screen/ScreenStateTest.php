<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Ui\Screen\Fixture\EmptyState;
use Raphp\Tests\Ui\Screen\Fixture\FilesState;
use Raphp\Tests\Ui\Screen\Fixture\NestedState;
use Raphp\Tests\Ui\Screen\Fixture\NotFinal;
use Raphp\Tests\Ui\Screen\Fixture\NotPromoted;
use Raphp\Tests\Ui\Screen\Fixture\NotReadonly;
use Raphp\Tests\Ui\Screen\Fixture\OtherState;
use Raphp\Tests\Ui\Screen\Fixture\PrivateProperty;
use Raphp\Tests\Ui\Screen\Fixture\Variadic;
use Raphp\Ui\Screen\InvalidStateException;
use Raphp\Ui\Screen\ScreenState;
use TypeError;

/**
 * A screen's state (plan P4.1): an immutable object replaced through its own constructor, a version that counts real
 * changes only, and a listener told about each.
 */
final class ScreenStateTest extends TestCase
{
    public function testTheInitialStateIsVersionZero(): void
    {
        $initial = new FilesState(path: '/home');
        $state = new ScreenState($initial);

        self::assertSame($initial, $state->get());
        self::assertSame(0, $state->version());
    }

    public function testUpdateChangesOnlyTheNamedPropertiesAndKeepsTheRest(): void
    {
        $state = new ScreenState(new FilesState(path: '/home', progress: 0.5));

        $state->update(busy: true);
        $state->update(result: '3 files', progress: 1.0);

        self::assertEquals(new FilesState(path: '/home', busy: true, progress: 1.0, result: '3 files'), $state->get());
        self::assertSame(2, $state->version());
    }

    public function testUpdateMakesANewObjectAndNeverChangesTheOldOne(): void
    {
        $before = new FilesState(path: '/a');
        $state = new ScreenState($before);

        $state->update(path: '/b');

        self::assertNotSame($before, $state->get());
        self::assertSame('/a', $before->path, 'whoever kept the old state still sees the old value');
        self::assertSame('/b', $state->get()->path);
    }

    public function testANullValueIsAChangeLikeAnyOther(): void
    {
        $state = new ScreenState(new FilesState(result: 'old'));

        $state->update(result: null);

        self::assertNull($state->get()->result);
        self::assertSame(1, $state->version());
    }

    public function testAChangeThatLeavesTheStateEqualIsNotAChange(): void
    {
        $told = 0;
        $state = new ScreenState(new FilesState(path: '/home'), static function () use (&$told): void {
            ++$told;
        });

        $state->update(path: '/home');
        $state->update();
        $state->replace(new FilesState(path: '/home'));

        self::assertSame(0, $state->version());
        self::assertSame(0, $told);
    }

    public function testValuesAreComparedStrictlySoNumericLookingStringsAreNotEqual(): void
    {
        $state = new ScreenState(new FilesState(path: '10'));

        $state->update(path: '1e1');

        self::assertSame(1, $state->version(), 'loose == would call these equal');
    }

    public function testANewObjectInsideTheStateCountsAsAChangeAndAKeptOneDoesNot(): void
    {
        $shared = new OtherState(path: '/x');
        $state = new ScreenState(new NestedState(item: $shared));

        $state->update(count: 0);
        $state->update(item: $shared);
        self::assertSame(0, $state->version(), 'the same object again is no change');

        $state->update(item: new OtherState(path: '/x'));
        self::assertSame(1, $state->version(), 'an equal but new object is compared by identity');
    }

    public function testTheListenerIsToldOfEachRealChangeWithTheOldAndNewStateAfterTheChange(): void
    {
        /** @var list<array{string, string, int}> $seen */
        $seen = [];
        $state = null;
        $state = new ScreenState(new FilesState(path: '/a'), static function (FilesState $old, FilesState $new) use (&$seen, &$state): void {
            self::assertInstanceOf(ScreenState::class, $state);
            $seen[] = [$old->path, $new->path, $state->version()];
        });

        $state->update(path: '/b');
        $state->update(path: '/b');
        $state->replace(new FilesState(path: '/c'));

        self::assertSame([['/a', '/b', 1], ['/b', '/c', 2]], $seen, 'the version is already the new one when the listener runs');
    }

    public function testAWrongTypeIsRefusedAndChangesNothing(): void
    {
        $state = new ScreenState(new FilesState());

        try {
            $state->update(busy: 'yes');
            self::fail('expected a refusal');
        } catch (InvalidStateException $refusal) {
            self::assertStringStartsWith(FilesState::class . ': ', $refusal->getMessage());
            self::assertStringContainsString('$busy', $refusal->getMessage());
            self::assertInstanceOf(TypeError::class, $refusal->getPrevious());
        }
        self::assertSame(0, $state->version());
        self::assertFalse($state->get()->busy);
    }

    public function testAnUnknownNameIsRefusedAndChangesNothing(): void
    {
        $state = new ScreenState(new FilesState());

        $this->assertRefused(static fn() => $state->update(busy: true, pathh: '/x'), FilesState::class . ' has no property "pathh"');
        self::assertSame(0, $state->version());
    }

    public function testAnUnnamedChangeIsRefused(): void
    {
        $state = new ScreenState(new FilesState());

        $this->assertRefused(static fn() => $state->update('/x'), FilesState::class . ': name each change, as in update(busy: true)');
        self::assertSame(0, $state->version());
    }

    public function testTheStateClassesOwnCheckStillRunsAndItsExceptionIsItsOwn(): void
    {
        $state = new ScreenState(new FilesState());
        $caught = null;

        try {
            $state->update(progress: 2.0);
        } catch (\Throwable $thrown) {
            $caught = $thrown;
        }

        self::assertInstanceOf(InvalidArgumentException::class, $caught, 'not wrapped: it is the application\'s own');
        self::assertSame('progress must be from 0 to 1', $caught->getMessage());
        self::assertSame(0.0, $state->get()->progress);
        self::assertSame(0, $state->version());
    }

    public function testReplaceTakesOnlyTheSameClass(): void
    {
        $state = new ScreenState(self::anyState());

        $this->assertRefused(
            static fn() => $state->replace(new OtherState()),
            'the state is a ' . FilesState::class . ', not a ' . OtherState::class,
        );
        self::assertSame(0, $state->version());
    }

    public function testAStateWithNoPropertiesIsAllowed(): void
    {
        $state = new ScreenState(new EmptyState());

        $state->update();

        self::assertSame(0, $state->version());
    }

    /**
     * @return iterable<string, array{object, non-empty-string}>
     */
    public static function badClasses(): iterable
    {
        yield 'not final' => [new NotFinal(), NotFinal::class . ": a screen's state must be a final readonly class"];
        yield 'not readonly' => [new NotReadonly(), NotReadonly::class . ": a screen's state must be a final readonly class"];
        yield 'parameter not promoted' => [new NotPromoted(), NotPromoted::class . ': constructor parameter "start" must be a promoted property'];
        yield 'variadic parameter' => [new Variadic(1, 2), Variadic::class . ': constructor parameter "items" must be a promoted property'];
        yield 'private property' => [new PrivateProperty(), PrivateProperty::class . ': property "hidden" must be public and set by the constructor'];
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('badClasses')]
    public function testAStateClassOfTheWrongShapeIsRefusedAtOnce(object $initial, string $message): void
    {
        $this->assertRefused(static fn() => new ScreenState($initial), $message);
    }

    public function testABadClassIsRefusedEveryTimeNotOnlyTheFirst(): void
    {
        $this->assertRefused(static fn() => new ScreenState(new NotFinal()), NotFinal::class);
        $this->assertRefused(static fn() => new ScreenState(new NotFinal()), NotFinal::class);
    }

    /** A state typed only as an object, so a test may hand it another class on purpose. */
    private static function anyState(): object
    {
        return new FilesState();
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
        } catch (InvalidStateException $refusal) {
            self::assertStringStartsWith($message, $refusal->getMessage());
        }
    }
}
