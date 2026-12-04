<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Event;

use Raphp\Async\DeferredFuture;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Event\UiEventDispatcher;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;

/**
 * R15, the third of its three golden tests (plan P4.4): a second click on a widget whose first handler is still
 * suspended in its Fiber.
 *
 * The policy (D65, your decision of 2026-12-01): **handlers run concurrently.** The second click starts a second
 * handler at once, alongside the first; nothing is dropped or queued. Both run to the end when released. The clicks
 * are real ones from the headless shim (`input.simulate`: down and up twice on the button), read through the event
 * loop as the application reads them. The timeline is pinned in `golden/double-click.json` (checked by hand).
 */
final class DoubleClickGoldenTest extends AsyncTestCase
{
    public function testASecondClickWhileTheFirstHandlerIsSuspendedStartsASecondHandlerAlongsideIt(): void
    {
        $timeline = [];
        $release = new DeferredFuture();
        $handlers = 0;
        $onClick = static function (UiEvent $event) use (&$timeline, &$handlers, $release): void {
            $mine = ++$handlers;
            $timeline[] = "handler {$mine} started (click on widget {$event->widgetId})";
            $release->getFuture()->await();
            $timeline[] = "handler {$mine} ended";
        };

        $shim = ShimFixture::library()->start();
        try {
            $tree = new VirtualTree(1, new WidgetIds());
            $batcher = new CommandBatcher($shim);
            $dispatcher = new UiEventDispatcher($tree, new Logger('test', [new MemoryHandler()]), batcher: $batcher);
            // How the shim's events are split between wake-ups of the loop is timing, so the clicks are counted
            // rather than placed on the timeline; the handlers' order is not timing.
            $clicks = 0;
            $shim->listen(static function (ShimEvent $event) use ($dispatcher, &$clicks): void {
                if ($event->type === 'click') {
                    ++$clicks;
                }
                $dispatcher->dispatch($event);
            });

            $batcher->queue([['op' => 'window.create', 'id' => 1, 'width' => 200, 'height' => 100]], 'open');
            $batcher->queue($tree->render(new Column(padding: 10, children: [new Button(label: 'Save', onClick: $onClick)])), 'render');
            $click = static fn(string $kind): array => ['op' => 'input.simulate', 'window' => 1, 'event' => ['kind' => $kind, 'x' => 20, 'y' => 20]];
            $batcher->queue([$click('pointer.down'), $click('pointer.up'), $click('pointer.down'), $click('pointer.up')], 'the user double-clicks');
            $batcher->flush();

            self::assertTrue($this->eventually(static function () use (&$handlers): bool {
                return $handlers === 2;
            }), 'both handlers started');
            $timeline[] = "clicks from the shim: {$clicks}";
            $timeline[] = "running while the first is suspended: {$dispatcher->running()}";
            $release->complete();
            $dispatcher->awaitIdle();
            $timeline[] = "running at the end: {$dispatcher->running()}";
            $timeline[] = 'batches unsettled: ' . $batcher->unsettled();
        } finally {
            $shim->close();
        }

        $actual = json_encode($timeline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $file = __DIR__ . '/golden/double-click.json';
        if (getenv('RAPHP_UPDATE_GOLDEN') === '1') {
            file_put_contents($file, $actual);
        }
        self::assertSame(file_get_contents($file), $actual);
        self::assertSame([], $this->loopErrors);
    }
}
