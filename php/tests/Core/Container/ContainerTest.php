<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\Container;

use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;
use function Raphp\Core\Container\autowire;

use Raphp\Core\Container\Container;
use Raphp\Core\Container\ContainerException;

use function Raphp\Core\Container\create;
use function Raphp\Core\Container\factory;
use function Raphp\Core\Container\get;

use Raphp\Core\Container\NotFoundException;

use function Raphp\Core\Container\value;

use Raphp\Tests\Support\FrozenClock;
use Raphp\Tests\Support\NeedsLoggerAndClock;

final class ContainerTest extends TestCase
{
    public function testPlainValuesAreTakenAsTheyAreAndClosuresAreFactories(): void
    {
        $logger = new NullLogger();
        $calls = new \ArrayObject();
        $container = new Container([
            LoggerInterface::class => $logger,
            'answer' => 42,
            'counted' => static function () use ($calls): int {
                $calls->append(1);

                return count($calls);
            },
            'callback' => value(static fn(): string => 'me'),
        ]);

        self::assertSame($logger, $container->get(LoggerInterface::class));
        self::assertSame(42, $container->get('answer'));
        self::assertSame(1, $container->get('counted'));
        $container->get('counted');
        self::assertCount(1, $calls);
        $callback = $container->get('callback');
        self::assertInstanceOf(\Closure::class, $callback);
        self::assertSame('me', $callback());
    }

    public function testAutowiringFillsConstructorsFromTypesAndSharesWhatItBuilds(): void
    {
        $container = new Container([LoggerInterface::class => new NullLogger(), ClockInterface::class => autowire(FrozenClock::class)]);

        $service = $container->get(NeedsLoggerAndClock::class);

        self::assertInstanceOf(NeedsLoggerAndClock::class, $service);
        self::assertSame($container->get(ClockInterface::class), $service->clock);
        self::assertSame($service, $container->get(NeedsLoggerAndClock::class));
    }

    public function testParametersMayBeGivenByNameDefaultedOrLeftNull(): void
    {
        $container = new Container([
            Greeting::class => autowire()->constructorParameter('name', get('name')),
            'name' => 'Ana',
        ]);

        $greeting = $container->get(Greeting::class);

        self::assertInstanceOf(Greeting::class, $greeting);
        self::assertSame(['Ana', 'hello', null, $container, null], [$greeting->name, $greeting->word, $greeting->logger, $greeting->container, $greeting->clock]);
    }

    public function testCreateFillsOnlyWhatItIsGiven(): void
    {
        $container = new Container([
            ContainerInterface::class => new Container(),
            Greeting::class => create()->constructorParameter('name', 'Bo')->constructorParameter('word', 'hi'),
        ]);

        $greeting = $container->get(Greeting::class);

        self::assertInstanceOf(Greeting::class, $greeting);
        self::assertSame(['Bo', 'hi'], [$greeting->name, $greeting->word]);
        self::assertNull($greeting->container);
    }

    public function testFactoriesGetTheirParametersByTypeAndByName(): void
    {
        $container = new Container([
            LoggerInterface::class => new NullLogger(),
            'line' => factory(static fn(ContainerInterface $c, LoggerInterface $logger, string $suffix, int $n = 3): string => $logger::class . $suffix . $n . ($c->has('line') ? '!' : ''))
                ->parameter('suffix', '/'),
        ]);

        self::assertSame(NullLogger::class . '/3!', $container->get('line'));
    }

    public function testHasKnowsDefinitionsAndClassesThatCanBeBuilt(): void
    {
        $container = new Container(['x' => 1]);
        $plain = new Container(['x' => 1], autowire: false);

        self::assertTrue($container->has('x'));
        self::assertTrue($container->has(ContainerInterface::class));
        self::assertTrue($container->has(\ArrayObject::class));
        self::assertFalse($container->has(LoggerInterface::class));
        self::assertFalse($container->has(Abstracted::class));
        self::assertFalse($container->has('y'));
        self::assertFalse($plain->has(\ArrayObject::class));
        self::assertTrue($plain->has('x'));
    }

    public function testAnUnknownIdIsNotFoundAndSaysWhatNeededIt(): void
    {
        $container = new Container();

        try {
            $container->get('nothing');
            self::fail('found');
        } catch (NotFoundExceptionInterface $error) {
            self::assertSame('nothing is defined as nothing', $error->getMessage());
        }

        try {
            $container->get(NeedsLoggerAndClock::class);
            self::fail('built');
        } catch (ContainerException $error) {
            self::assertNotInstanceOf(NotFoundException::class, $error);
            self::assertSame('cannot fill $logger of ' . NeedsLoggerAndClock::class . '::__construct(): nothing is defined as ' . LoggerInterface::class, $error->getMessage());
        }

        self::failsWith(static fn(): mixed => $container->get(Greeting::class), ContainerException::class, 'cannot fill $name of ' . Greeting::class . '::__construct(): give it by name');
    }

    public function testAMissingReferenceSaysWhichChainNeededIt(): void
    {
        $container = new Container(['a' => get('b'), 'b' => get('c')]);

        self::failsWith(static fn(): mixed => $container->get('a'), NotFoundException::class, 'nothing is defined as c (needed by b <- a)');
    }

    public function testACircularDependencyIsReportedWithItsChain(): void
    {
        $container = new Container(['a' => get('b'), 'b' => get('c'), 'c' => get('b')]);

        self::failsWith(static fn(): mixed => $container->get('a'), ContainerException::class, 'circular dependency: b -> c -> b');
    }

    public function testAFailedBuildIsTriedAgainNextTime(): void
    {
        $tries = new \ArrayObject();
        $container = new Container(['flaky' => static function () use ($tries): string {
            $tries->append(1);
            if (count($tries) === 1) {
                throw new \RuntimeException('not yet');
            }

            return 'ok';
        }]);

        try {
            $container->get('flaky');
            self::fail('built');
        } catch (\RuntimeException $error) {
            self::assertSame('not yet', $error->getMessage());
        }

        self::assertSame('ok', $container->get('flaky'));
    }

    public function testAFiberAskingForAServiceAnotherIsStillBuildingWaitsForTheSameOne(): void
    {
        $built = 0;
        $container = new Container(['slow' => static function () use (&$built): object {
            delay(0.02);
            $built++;

            return new \stdClass();
        }]);

        $first = async(static fn(): mixed => $container->get('slow'));
        $second = async(static fn(): mixed => $container->get('slow'));

        self::assertSame($first->await(), $second->await());
        self::assertSame(1, $built);
    }

    public function testAFiberWaitingForAFailedBuildGetsItsError(): void
    {
        $container = new Container(['slow' => static function (): never {
            delay(0.02);

            throw new \RuntimeException('broken');
        }]);

        $first = async(static fn(): mixed => $container->get('slow'));
        $second = async(static fn(): mixed => $container->get('slow'));

        foreach ([$first, $second] as $future) {
            try {
                $future->await();
                self::fail('built');
            } catch (\RuntimeException $error) {
                self::assertSame('broken', $error->getMessage());
            }
        }
    }

    public function testClassesThatCannotBeBuiltSaySo(): void
    {
        $container = new Container([Abstracted::class => autowire(), 'missing' => autowire('No\\Such\\Thing')]);

        try {
            $container->get(Abstracted::class);
            self::fail('built');
        } catch (ContainerException $error) {
            self::assertSame(Abstracted::class . ' cannot be built: it is abstract, an interface or its constructor is not public', $error->getMessage());
        }

        self::failsWith(static fn(): mixed => $container->get('missing'), NotFoundException::class, 'No\\Such\\Thing is not a class');
    }

    public function testUnionTypesTakeTheFirstTypeKnownAndMakeBuildsAFreshOne(): void
    {
        $container = new Container([ClockInterface::class => autowire(FrozenClock::class)]);

        $first = $container->make(Unioned::class);
        $second = $container->make(Unioned::class);

        self::assertInstanceOf(FrozenClock::class, $first->either);
        self::assertNotSame($first, $second);
        self::assertSame($container, $container->get(Container::class));
    }

    /**
     * @param callable(): mixed $call
     * @param class-string<\Throwable> $class
     */
    private static function failsWith(callable $call, string $class, string $message): void
    {
        try {
            $call();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error);
            self::assertSame($message, $error->getMessage());

            return;
        }
        self::fail('no exception');
    }
}

final readonly class Greeting
{
    public function __construct(
        public string $name,
        public ?LoggerInterface $logger,
        public ?ContainerInterface $container,
        public string $word = 'hello',
        public ?ClockInterface $clock = null,
    ) {}
}

abstract class Abstracted {}

final readonly class Unioned
{
    public function __construct(public LoggerInterface|ClockInterface $either) {}
}
