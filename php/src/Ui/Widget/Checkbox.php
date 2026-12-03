<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Closure;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Widget\Internal\Check;

/**
 * A check box with a label. The shim does not change `checked` by itself: a click calls `onToggle`, and the box
 * shows what the next render says.
 */
final readonly class Checkbox implements Widget
{
    /**
     * @param string $label at most 64 KiB of UTF-8
     * @param (Closure(bool, UiEvent): mixed)|null $onToggle runs on a click with the value the box asks for, `!checked` (P4.4)
     *
     * @throws InvalidWidgetException when a value is out of range
     */
    public function __construct(
        public string $label = '',
        public bool $checked = false,
        public bool $enabled = true,
        public ?Closure $onToggle = null,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('Checkbox', $key, $accessibleLabel, $grow);
        Check::text('Checkbox', 'label', $label);
    }

    public function type(): string
    {
        return 'checkbox';
    }

    public function role(): Role
    {
        return Role::CheckBox;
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
        return ['label' => $this->label, 'checked' => $this->checked, 'enabled' => $this->enabled, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return [];
    }
}
