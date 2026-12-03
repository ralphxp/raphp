<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Raphp\Ui\Widget\Internal\Check;

/**
 * Lays its children out as a vertical stack (flexbox, `docs/protocol/layout.md`): each keeps at least its own size, and
 * the space left over goes to the children with a `grow`.
 */
final readonly class Column implements Widget
{
    /** @var list<Widget> */
    public array $children;

    /**
     * @param array<array-key, Widget|null> $children in order; a null is left out
     * @param float $gap logical pixels between two children, 0 to 10,000
     * @param float $padding logical pixels inside the edge, 0 to 10,000
     * @param float $grow its share of the space left over in its own parent, 0 to 1,000
     *
     * @throws InvalidWidgetException when a value is out of range or two children have the same key
     */
    public function __construct(
        array $children = [],
        public float $gap = 0,
        public float $padding = 0,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('Column', $key, $accessibleLabel, $grow);
        Check::number('Column', 'gap', $gap, 0, 10_000);
        Check::number('Column', 'padding', $padding, 0, 10_000);
        $this->children = Check::children('Column', $children);
    }

    public function type(): string
    {
        return 'column';
    }

    public function role(): Role
    {
        return Role::Group;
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
        return ['gap' => $this->gap, 'padding' => $this->padding, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return $this->children;
    }
}
