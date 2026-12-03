<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Closure;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Widget\Internal\Check;

/** A push button. `onClick` runs on a click, Enter or Space while it has the focus. */
final readonly class Button implements Widget
{
    /**
     * @param string $label at most 64 KiB of UTF-8
     * @param (Closure(UiEvent): mixed)|null $onClick runs on a click (P4.4); it may take no arguments
     *
     * @throws InvalidWidgetException when a value is out of range
     */
    public function __construct(
        public string $label = '',
        public bool $enabled = true,
        public ?Closure $onClick = null,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('Button', $key, $accessibleLabel, $grow);
        Check::text('Button', 'label', $label);
    }

    public function type(): string
    {
        return 'button';
    }

    public function role(): Role
    {
        return Role::Button;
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
        return ['label' => $this->label, 'enabled' => $this->enabled, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return [];
    }
}
