<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Batch;

use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;

/**
 * R15, the second of its three golden tests (plan P4.3): a batch with a command about a widget that does not exist.
 *
 * The shim's contract (`shim-commands.md`, rule 5): the bad command changes nothing, the rest of the batch still
 * applies, and the `error` event carries the batch id and the command's index, before the batch's `batch.done`.
 * The batcher turns that batch and index back into the very command and the origin it was queued with. The events
 * and what they lead back to are pinned in `golden/bad-id-batch.json` (checked by hand).
 */
final class BadIdBatchGoldenTest extends TestCase
{
    public function testAnErrorAboutABadIdIsTiedToItsBatchAndLeadsBackToTheCommand(): void
    {
        $shim = ShimFixture::library()->start();
        try {
            $batcher = new CommandBatcher($shim);
            $tree = new VirtualTree(1, new WidgetIds());

            $batcher->queue([['op' => 'window.create', 'id' => 1, 'title' => 'R15']], 'open window 1');
            $batcher->queue($tree->render(new Column(children: [new Label(text: 'Status'), new Button(label: 'Retry')])), 'window 1 render');
            $batcher->queue([['op' => 'widget.set', 'id' => 999, 'props' => ['text' => 'from a stale handler']]], 'a handler holding an old id');
            $batcher->queue([['op' => 'window.set', 'id' => 1, 'title' => 'R15 (after the error)']], 'retitle');
            $batches = $batcher->flush();
            $shim->advance(0);
            $events = $shim->drain();
            $widgets = $shim->diagnostics()['widgets'] ?? null;
        } finally {
            $shim->close();
        }

        self::assertSame([1], $batches, 'everything queued in one turn went in one batch');
        $record = [];
        foreach ($events as $event) {
            if ($event->type === 'error' || $event->type === 'batch.done') {
                $record[] = $this->describe($event, $batcher);
            }
        }

        $actual = json_encode(['batches' => $batches, 'events' => $record, 'widgets_alive' => $widgets], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $file = __DIR__ . '/golden/bad-id-batch.json';
        if (getenv('RAPHP_UPDATE_GOLDEN') === '1') {
            file_put_contents($file, $actual);
        }
        self::assertSame(file_get_contents($file), $actual);
    }

    /**
     * An event, with what its batch and index lead back to.
     *
     * @return array<string, mixed>
     */
    private function describe(ShimEvent $event, CommandBatcher $batcher): array
    {
        $fields = $event->fields;
        $described = ['type' => $event->type, 'batch' => $fields['batch'] ?? null];
        if ($event->type === 'error') {
            $described += ['index' => $fields['index'] ?? null, 'code' => $fields['code'] ?? null, 'target' => $fields['target'] ?? null];
            $batch = $fields['batch'] ?? null;
            $index = $fields['index'] ?? null;
            $sent = is_int($batch) && is_int($index) ? $batcher->sent($batch, $index) : null;
            $described['leads_back_to'] = $sent === null ? null : ['origin' => $sent->origin, 'command' => $sent->command];
        } else {
            $described += ['applied' => $fields['applied'] ?? null, 'failed' => $fields['failed'] ?? null];
        }

        return $described;
    }
}
