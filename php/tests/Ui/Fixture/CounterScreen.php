<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Fixture;

use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\Widget;
use RuntimeException;

/**
 * A label with a count and a button that adds `$step` to it, one `update()` at a time. A state marked `broken`
 * makes `build()` throw.
 *
 * @implements Screen<CounterState>
 */
final class CounterScreen implements Screen
{
    public int $builds = 0;

    public function __construct(private readonly int $step = 1) {}

    public function initialState(): object
    {
        return new CounterState();
    }

    public function build(ScreenState $state): Widget
    {
        ++$this->builds;
        $current = $state->get();
        if ($current->broken) {
            throw new RuntimeException('this screen cannot be built');
        }

        return new Column(children: [
            new Label(text: "Count: {$current->count}", key: 'count'),
            new Button(label: 'Add', key: 'add', onClick: function () use ($state): void {
                for ($i = 0; $i < $this->step; ++$i) {
                    $state->update(count: $state->get()->count + 1);
                }
            }),
        ]);
    }
}
