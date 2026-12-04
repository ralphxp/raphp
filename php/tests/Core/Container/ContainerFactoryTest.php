<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\Container;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Core\Config\Config;
use Raphp\Core\Container\ContainerFactory;

use function Raphp\Core\Container\factory;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Core\Logging\StreamHandler;
use Raphp\Filesystem\CooperativeFilesystem;
use Raphp\Filesystem\Filesystem;
use Raphp\Tests\Support\ConfigFixture;
use Raphp\Tests\Support\FrozenClock;
use Raphp\Tests\Support\NeedsLoggerAndClock;

final class ContainerFactoryTest extends TestCase
{
    private function logger(mixed $logger): Logger
    {
        self::assertInstanceOf(Logger::class, $logger);

        return $logger;
    }

    private function levelOf(Logger $logger): LogLevel
    {
        $handlers = $logger->getHandlers();
        self::assertCount(1, $handlers);
        self::assertInstanceOf(StreamHandler::class, $handlers[0]);

        return $handlers[0]->getLevel();
    }

    public function testItKnowsItsOwnServicesAndNothingElse(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config());

        self::assertTrue($container->has(Config::class));
        self::assertTrue($container->has(LoggerInterface::class));
        self::assertTrue($container->has(ClockInterface::class));
        self::assertTrue($container->has(Filesystem::class));
        self::assertFalse($container->has('does.not.exist'));
    }

    public function testTheFilesystemServiceIsTheCooperativeOne(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config());

        self::assertInstanceOf(CooperativeFilesystem::class, $container->get(Filesystem::class));
    }

    public function testAnUnknownServiceThrowsAPsr11NotFoundException(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config());

        $this->expectException(NotFoundExceptionInterface::class);

        $container->get('does.not.exist');
    }

    public function testTheConfigIsAvailableAsTheSameInstance(): void
    {
        $config = ConfigFixture::config();
        $container = (new ContainerFactory())->create($config);

        self::assertSame($config, $container->get(Config::class));
    }

    public function testTheLoggerHonoursTheConfiguredLevel(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config(LogLevel::Warning));

        $logger = $this->logger($container->get(LoggerInterface::class));

        self::assertSame(LogLevel::Warning, $this->levelOf($logger));
    }

    public function testTheLoggerTakesItsTimeFromTheContainersClock(): void
    {
        $frozen = new FrozenClock(new DateTimeImmutable('2001-01-01T00:00:00+00:00'));
        $container = (new ContainerFactory())->create(ConfigFixture::config(), [ClockInterface::class => $frozen]);
        $logger = $this->logger($container->get(LoggerInterface::class));
        $capture = new MemoryHandler();
        $logger = $logger->withHandlers([$capture]);

        $logger->info('stamped');

        $records = $capture->getRecords();
        self::assertCount(1, $records);
        self::assertSame('2001-01-01T00:00:00+00:00', $records[0]->datetime->format('c'));
    }

    public function testTheClockIsTheSystemClock(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config());

        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
    }

    public function testServicesAreSharedInstances(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config());

        self::assertSame($container->get(LoggerInterface::class), $container->get(LoggerInterface::class));
        self::assertSame($container->get(ClockInterface::class), $container->get(ClockInterface::class));
    }

    public function testAutowiringInjectsTheRegisteredServices(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config());

        $service = $container->get(NeedsLoggerAndClock::class);

        self::assertInstanceOf(NeedsLoggerAndClock::class, $service);
        self::assertSame($container->get(LoggerInterface::class), $service->logger);
        self::assertSame($container->get(ClockInterface::class), $service->clock);
    }

    public function testOverridesReplaceTheDefaultsAndReachAutowiredServices(): void
    {
        $frozen = new FrozenClock(new DateTimeImmutable('2026-11-06T12:00:00+00:00'));
        $container = (new ContainerFactory())->create(ConfigFixture::config(), [ClockInterface::class => $frozen]);

        self::assertSame($frozen, $container->get(ClockInterface::class));
        $service = $container->get(NeedsLoggerAndClock::class);
        self::assertInstanceOf(NeedsLoggerAndClock::class, $service);
        self::assertSame($frozen, $service->clock);
    }

    public function testTwoContainersDoNotShareState(): void
    {
        $factory = new ContainerFactory();
        $first = $factory->create(ConfigFixture::config(LogLevel::Debug));
        $second = $factory->create(ConfigFixture::config(LogLevel::Error));

        $firstLogger = $this->logger($first->get(LoggerInterface::class));
        $secondLogger = $this->logger($second->get(LoggerInterface::class));
        self::assertNotSame($firstLogger, $secondLogger);
        self::assertSame(LogLevel::Debug, $this->levelOf($firstLogger));
        self::assertSame(LogLevel::Error, $this->levelOf($secondLogger));
    }

    public function testOverridesMayBeFactoriesThatAskForOtherServices(): void
    {
        $container = (new ContainerFactory())->create(ConfigFixture::config(), [
            'greeting' => factory(static fn(Config $config): string => "hello from {$config->name}"),
        ]);

        self::assertSame('hello from ' . ConfigFixture::config()->name, $container->get('greeting'));
    }
}
