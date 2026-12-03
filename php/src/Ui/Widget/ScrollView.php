<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Raphp\Ui\Widget\Internal\Check;

/**
 * Shows one child that may be larger than itself, scrolled by the wheel in the shim (the offset never crosses to
 * PHP per scroll step). Give it a `grow`, or it is only as large as its child and never scrolls.
 */
final readonly class ScrollView implements Widget
{
    /**
     * @throws InvalidWidgetException when a value is out of range
     */
    public function __construct(
        public ?Widget $child = null,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('ScrollView', $key, $accessibleLabel, $grow);
    }

    public function type(): string
    {
        return 'scroll_view';
    }

    public function role(): Role
    {
        return Role::ScrollView;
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
        return ['grow' => $this->grow];
    }

    public function children(): array
    {
        return $this->child === null ? [] : [$this->child];
    }
}
