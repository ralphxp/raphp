<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Core\App;
use Raphp\Core\App\AppWorker;

/** The builder of `bootstrap/app.php` (P11.1, D99): settings and `.env`, workers, commands, each call a new builder. */
final class AppBuilderTest extends TestCase
{
    private const string APP = __DIR__ . '/../../Fixtures/skeleton';

    public function testSettingsComeFromTheConfigFolderAndDotEnvUnlessTurnedOff(): void
    {
        $app = App::configure(self::APP . '/')->create();
        self::assertSame(realpath(self::APP), realpath($app->basePath));
        self::assertStringEndsNotWith('/', $app->basePath);
        self::assertSame('Skeleton fixture', $app->settings->get('app.name'));

        self::assertSame('nameless', App::configure(self::APP)->withConfig(dotEnv: null)->create()->settings->get('app.name'));
        self::assertSame([], App::configure(self::APP)->withConfig('nothing-here')->create()->settings->all());
    }

    public function testEachCallReturnsANewBuilder(): void
    {
        $plain = App::configure(self::APP);
        $with = $plain->withCommand('hello', 'say hello', static fn(): int => 0);
        self::assertNotSame($plain, $with);
        self::assertSame([], $plain->create()->commands());
        self::assertSame(['hello'], array_keys($with->create()->commands()));
        self::assertSame(['hello', 'bye'], array_keys($with->withCommand('bye', 'say bye', static fn(): int => 0)->create()->commands()), 'commands add up');
    }

    public function testWorkersAndCommandsAreChecked(): void
    {
        $worker = new AppWorker('one', static function (): void {});
        try {
            App::configure(self::APP)->withWorkers($worker)->withWorkers(new AppWorker('one', static function (): void {}));
            self::fail('two workers of one name');
        } catch (InvalidArgumentException $e) {
            self::assertSame('two workers are named one', $e->getMessage());
        }
        foreach (['serve', 'help', 'Upper', '', 'two words'] as $name) {
            try {
                App::configure(self::APP)->withCommand($name, '', static fn(): int => 0);
                self::fail("command {$name}");
            } catch (InvalidArgumentException $e) {
                self::assertStringStartsWith("{$name} cannot be a command's name", $e->getMessage());
            }
        }
        foreach (['', '1st', 'a b'] as $name) {
            try {
                new AppWorker($name, static function (): void {});
                self::fail("worker {$name}");
            } catch (InvalidArgumentException) {
            }
        }
        $this->expectException(InvalidArgumentException::class);
        new AppWorker('pool', static function (): void {}, pool: 0);
    }
}
