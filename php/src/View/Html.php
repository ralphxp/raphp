<?php

declare(strict_types=1);

namespace Raphp\View;

use Stringable;

/**
 * HTML that is safe to print as it is (plan P11.5): what `$raw()` marks, and what partials, sections and views give.
 * `$e()` prints it unchanged, so nothing is escaped twice.
 */
final readonly class Html implements Stringable
{
    public function __construct(public string $html) {}

    public function __toString(): string
    {
        return $this->html;
    }
}
