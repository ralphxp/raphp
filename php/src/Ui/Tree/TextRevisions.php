<?php

declare(strict_types=1);

namespace Raphp\Ui\Tree;

/**
 * For each text input, the revision of the user's text that the application has been told about
 * (`docs/protocol/text-input.md`, R15 rule 6).
 *
 * The shim counts the user's changes to an input's text (the revision only goes up; a PHP set does not change it).
 * Event dispatch records a revision when it hands the text to the application (`onChange`, `onSubmit`); the virtual
 * tree sends that revision as `base_rev` with every new `text`. If the user has typed since, the shim refuses the
 * set (`stale_text`) and keeps what the user typed: a value built from older state never overwrites newer typing.
 */
final class TextRevisions
{
    /** @var array<int, int> by widget id */
    private array $committed = [];

    /** Records that the application has been told the text at `$revision` (a lower one than known is ignored). */
    public function committed(int $widget, int $revision): void
    {
        $this->committed[$widget] = max($revision, $this->committed[$widget] ?? 0);
    }

    /** The revision the application's value of this input is based on: 0 when it has been told of no typing. */
    public function baseOf(int $widget): int
    {
        return $this->committed[$widget] ?? 0;
    }

    /** Forgets a widget that is gone. */
    public function forget(int $widget): void
    {
        unset($this->committed[$widget]);
    }
}
