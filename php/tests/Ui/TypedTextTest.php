<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Core\Kernel;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Tests\Support\WorkerFixture;
use Raphp\Tests\Ui\Fixture\QueryScreen;
use Raphp\Tests\Ui\Fixture\QueryState;
use Raphp\Ui\Application;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Event\UiEventDispatcher;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Tree\TextRevisions;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Window;
use Raphp\Ui\WorkerClient;
use RuntimeException;

/**
 * The done-when of plan P4.6 (R15 rule 6), with the real shim: a re-render, triggered by a worker's progress or by
 * a commit, never overwrites what the user typed after the last commit.
 *
 * What the shim's input holds is read the only way PHP can: the user types one more character, and the
 * `text.changed` it causes carries the whole text.
 */
final class TypedTextTest extends TestCase
{
    private Shim $shim;

    private MemoryHandler $logs;

    /** @var list<UiEvent> */
    private array $texts = [];

    protected function setUp(): void
    {
        $this->shim = ShimFixture::library()->start();
        $this->logs = new MemoryHandler();
        $this->texts = [];
    }

    protected function tearDown(): void
    {
        if (isset($this->shim)) { // unset when setUp skipped the test (no shim built)
            $this->shim->close();
        }
    }

    /**
     * A worker reports progress every 10 ms while the user types, pauses long enough for a commit, and types on:
     * dozens of re-renders happen mid-typing, and not one character is lost.
     */
    #[Group('slow')]
    public function testWorkerProgressRendersWhileTheUserTypesLoseNothing(): void
    {
        $logger = new Logger('test', [$this->logs]);
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
        $supervisor->register(new WorkerDefinition('main', (new SelfCommand())->resolve(WorkerFixture::script('worker.php'))));
        $client = new WorkerClient($supervisor, 'main');
        $app = $this->application($logger, $supervisor, debounce: 0.1);
        $window = $app->open(new QueryScreen(), new Window(width: 300, height: 120));
        $result = [];

        $exit = $app->run(function (Application $app) use ($supervisor, $client, $window, &$result): void {
            $supervisor->awaitReady('main');
            $state = $this->state($app, $window);
            $input = $this->inputId($app);
            $this->send([['op' => 'widget.focus', 'id' => $input]]);

            $progressReports = 0;
            $job = async(static fn(): mixed => $client->call('count', ['steps' => 80, 'pause' => 0.01], onProgress: static function (array $fields) use ($state, &$progressReports): void {
                ++$progressReports;
                $done = $fields['done'] ?? 0;
                $state->update(progress: (is_int($done) ? $done : 0) / 80);
            }));

            $batchesBefore = $this->batches();
            $this->type('the quick brown ', 0.012);
            delay(0.25); // a pause longer than the debounce: a commit, while the progress goes on
            $committedMidway = $state->get()->query;
            $this->type('fox jumps', 0.012);
            $steps = $job->await();
            $renders = $this->batches() - $batchesBefore;

            $result = [
                'committed midway' => $committedMidway,
                'shim text' => $this->probe(),
                'progress reports' => $progressReports,
                'steps' => $steps,
                'batches while typing' => $renders,
            ];
            delay(0.25);
            $result['state at the end'] = $state->get()->query;
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertSame('the quick brown ', $result['committed midway'], 'the pause committed what was typed so far');
        self::assertSame('the quick brown fox jumpsZ', $result['shim text'], 'nothing typed was lost: ' . json_encode($result));
        self::assertSame('the quick brown fox jumpsZ', $result['state at the end'], 'and the state caught up');
        self::assertSame(80, $result['steps']);
        self::assertGreaterThanOrEqual(30, $result['batches while typing'], 'the progress re-rendered the screen many times while the user typed');
    }

    /**
     * The worst moment: the application commits "ab" and, before the render carrying "ab" reaches the shim, the user
     * types "X". The render's text carries `base_rev` 2; the shim is at 3; it refuses the text and keeps "abX". The
     * progress bar in the same render still moves. Then the commit of "abX" catches the state up.
     */
    public function testATextBuiltBeforeTheUsersLatestTypingIsRefusedAndTheTypingKept(): void
    {
        $screen = new QueryScreen();
        $app = $this->application(new Logger('test', [$this->logs]), debounce: 0);
        $window = $app->open($screen, new Window(width: 300, height: 120));
        $result = [];

        $exit = $app->run(function (Application $app) use ($screen, $window, &$result): void {
            delay(0.05);
            $state = $this->state($app, $window);
            $raced = false;
            $screen->afterCommit = function (string $text) use ($state, &$raced): void {
                if ($text === 'ab' && !$raced) {
                    $raced = true;
                    $state->update(progress: 0.5); // a progress report arrives in the same turn
                    // The user types now: this reaches the shim before the render this commit causes.
                    $this->shim->send([self::typing('X')]);
                }
            };

            $this->send([['op' => 'widget.focus', 'id' => $this->inputId($app)]]);
            $this->type('a', 0.03);
            $this->type('b', 0.1);

            $result = ['raced' => $raced, 'shim text' => $this->probe()];
            delay(0.1);
            $result['state'] = $state->get();
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertTrue($result['raced']);
        self::assertSame('abXZ', $result['shim text'], 'the X typed after the commit was kept');
        self::assertInstanceOf(QueryState::class, $result['state']);
        self::assertSame('abXZ', $result['state']->query);
        self::assertSame(0.5, $result['state']->progress);
        self::assertTrue($this->logs->hasDebugThatContains('the shim refused a command'), 'the stale text was refused');
        self::assertFalse($this->logs->hasWarningRecords());
    }

    /**
     * The control: the same race with no `base_rev` (a tree without `TextRevisions`) loses the X. So the test above
     * can tell the difference, and `base_rev` is what makes it.
     */
    public function testWithoutBaseRevTheSameRaceLosesTheTyping(): void
    {
        $ids = new WidgetIds();
        $tree = new VirtualTree(1, $ids); // no TextRevisions
        $batcher = new CommandBatcher($this->shim);
        $dispatcher = new UiEventDispatcher($tree, new Logger('test', [$this->logs]), batcher: $batcher);
        $this->shim->listen(function (ShimEvent $event) use ($dispatcher): void {
            if ($event->type === 'text.changed') {
                $this->texts[] = new UiEvent($event->type, $event->fields);
            }
            $dispatcher->dispatch($event);
        });

        $render = static fn(string $query): array => $tree->render(new \Raphp\Ui\Widget\Column(children: [new TextInput(value: $query, key: 'query')]));
        $batcher->queue([['op' => 'window.create', 'id' => 1], ...$render('')]);
        $batcher->flush();
        $input = $tree->childIds((int) $tree->rootId())[0];
        $this->send([['op' => 'widget.focus', 'id' => $input]]);
        $this->type('a', 0.02);
        $this->type('b', 0.02);
        delay(0.05);

        // The application commits "ab"; the user types X before the render; the render sends "ab" with no base_rev.
        $this->shim->send([self::typing('X')]);
        $batcher->queue($render('ab'));
        $batcher->flush();
        delay(0.05);

        self::assertSame('abZ', $this->probe(), 'without base_rev the X is overwritten');
    }

    private function application(Logger $logger, ?Supervisor $supervisor = null, float $debounce = 0.3): Application
    {
        $kernel = new Kernel($logger, 10.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in these tests");
        });
        $record = function (UiEvent $event): void {
            $this->texts[] = $event;
        };
        $listeners = new readonly class ($record) implements EventDispatcherInterface {
            /** @param \Closure(UiEvent): void $record */
            public function __construct(private \Closure $record) {}

            public function dispatch(object $event): object
            {
                if ($event instanceof UiEvent && $event->type === 'text.changed') {
                    ($this->record)($event);
                }

                return $event;
            }
        };

        return new Application($kernel, $this->shim, $logger, $supervisor, $listeners, textDebounce: $debounce);
    }

    /** @return ScreenState<QueryState> */
    private function state(Application $app, int $window): ScreenState
    {
        $state = $app->state($window);
        self::assertNotNull($state);
        self::assertInstanceOf(QueryState::class, $state->get());

        /** @var ScreenState<QueryState> $state */
        return $state;
    }

    private function inputId(Application $app): int
    {
        for ($id = 1; $id < 50; ++$id) {
            if ($app->widget($id) instanceof TextInput) {
                return $id;
            }
        }
        self::fail('no text input');
    }

    /** The user types `$text`, one character at a time, `$pause` seconds apart. */
    private function type(string $text, float $pause): void
    {
        foreach (mb_str_split($text) as $character) {
            $this->send([self::typing($character)]);
            delay($pause);
        }
    }

    /** Types one more character and returns the whole text the shim's input then holds. */
    private function probe(): string
    {
        $seen = count($this->texts);
        $this->send([self::typing('Z')]);
        $deadline = hrtime(true) + 3_000_000_000;
        while (count($this->texts) === $seen && hrtime(true) < $deadline) {
            delay(0.005);
        }
        $last = $this->texts[count($this->texts) - 1] ?? null;
        $text = $last?->fields['text'] ?? null;

        return is_string($text) ? $text : '(no text.changed)';
    }

    /** @return array<string, mixed> */
    private static function typing(string $text): array
    {
        return ['op' => 'input.simulate', 'window' => 1, 'event' => ['kind' => 'text', 'text' => $text]];
    }

    /**
     * @param list<array<string, mixed>> $commands
     */
    private function send(array $commands): void
    {
        $this->shim->send($commands);
    }

    private function batches(): int
    {
        $batches = $this->shim->diagnostics()['batches'] ?? 0;

        return is_int($batches) ? $batches : 0;
    }

    private function logged(): string
    {
        return implode(' | ', array_map(static function ($record): string {
            $exception = $record->context['exception'] ?? null;

            return $record->message . ($exception instanceof \Throwable ? ': ' . $exception->getMessage() : '');
        }, $this->logs->getRecords()));
    }
}
