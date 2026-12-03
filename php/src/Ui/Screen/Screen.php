<?php

declare(strict_types=1);

namespace Raphp\Ui\Screen;

use Raphp\Ui\Widget\Widget;

/**
 * One screen of an application: its starting state and how it looks for a given state (FRAMEWORK 8.2).
 *
 * `build()` must be a pure function of the state: same state, same widgets. The framework calls it again after
 * every change of the state and sends the shim only the difference (P4.2). Handlers set on the widgets reach the
 * state through the `ScreenState` passed in, not through globals:
 *
 * ```php
 * new Button(label: 'Scan', onClick: fn () => $state->update(busy: true));
 * ```
 *
 * @template T of object a `final readonly` class whose constructor promotes every property (see {@see ScreenState})
 */
interface Screen
{
    /** @return T */
    public function initialState(): object;

    /** @param ScreenState<T> $state */
    public function build(ScreenState $state): Widget;
}
