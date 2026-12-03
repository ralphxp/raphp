<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Raphp\Ui\Widget\Internal\Check;

/**
 * How far a task has got, from 0 to 1. `indeterminate` shows a sweeping bar the shim animates by itself, for work
 * whose length is unknown; `value` is then ignored.
 */
final readonly class ProgressBar implements Widget
{
    /**
     * @param float $value 0 to 1
     *
     * @throws InvalidWidgetException when a value is out of range
     */
    public function __construct(
        public float $value = 0,
        public bool $indeterminate = false,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('ProgressBar', $key, $accessibleLabel, $grow);
        Check::number('ProgressBar', 'value', $value, 0, 1);
    }

    public function type(): string
    {
        return 'progress_bar';
    }

    public function role(): Role
    {
        return Role::ProgressIndicator;
    }

    public function key(): ?string
    {
        return $this->key;
    }

    public function accessibleLabel(): ?string
    {
        return $this->accessibleLabel;
    }

    public function props(): array
    {
        return ['value' => $this->value, 'indeterminate' => $this->indeterminate, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return [];
    }
}
