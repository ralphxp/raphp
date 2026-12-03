<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Fixture;

use Raphp\Async\DeferredFuture;
use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Widget;

/**
 * One button whose handler waits for `$release`, which a test may never complete.
 *
 * @implements Screen<CounterState>
 */
final readonly class WaitingScreen implements Screen
{
    /** @param DeferredFuture<null> $release */
    public function __construct(private DeferredFuture $release) {}

    public function initialState(): object
    {
        return new CounterState();
    }

    public function build(ScreenState $state): Widget
    {
        return new Button(label: 'Wait', onClick: fn() => $this->release->getFuture()->await());
    }
}
