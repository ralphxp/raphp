<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Fixture;

use Closure;
use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;

/**
 * A text input whose committed text is the state's `query`, and a progress bar a worker moves. `$afterCommit`, if
 * given, runs right after each commit (a test uses it to make the user type at exactly that moment).
 *
 * @implements Screen<QueryState>
 */
final class QueryScreen implements Screen
{
    /** @param (Closure(string): void)|null $afterCommit */
    public function __construct(public ?Closure $afterCommit = null) {}

    public function initialState(): object
    {
        return new QueryState();
    }

    public function build(ScreenState $state): Widget
    {
        $current = $state->get();

        return new Column(padding: 8, gap: 8, children: [
            new TextInput(value: $current->query, key: 'query', onChange: function (string $text) use ($state): void {
                $state->update(query: $text);
                if ($this->afterCommit !== null) {
                    ($this->afterCommit)($text);
                }
            }),
            new ProgressBar(value: $current->progress, key: 'progress'),
        ]);
    }
}
