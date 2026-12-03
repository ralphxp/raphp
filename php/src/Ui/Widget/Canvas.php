<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Raphp\Ui\Widget\Internal\Check;

/**
 * Custom drawing (FRAMEWORK 8.9): a draw list of `rect`, `line`, `path`, `circle` and `text` operations in logical
 * pixels from the canvas's corner (`docs/protocol/canvas.md`). Each operation is checked by the shim, which refuses
 * a wrong list whole and keeps the old drawing; here only its shape and length are checked. Animation belongs in
 * the shim: setting a new list for every frame is possible but costly (F68).
 */
final readonly class Canvas implements Widget
{
    /** @var list<array<string, mixed>> */
    public array $ops;

    /**
     * @param array<array-key, array<string, mixed>> $ops a list of at most 4,096 operations
     * @param float $width logical pixels, 0 to 10,000
     * @param float $height logical pixels, 0 to 10,000
     *
     * @throws InvalidWidgetException when a value is out of range or `ops` is not a list
     */
    public function __construct(
        array $ops = [],
        public float $width = 200,
        public float $height = 150,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('Canvas', $key, $accessibleLabel, $grow);
        Check::number('Canvas', 'width', $width, 0, 10_000);
        Check::number('Canvas', 'height', $height, 0, 10_000);
        if (!array_is_list($ops)) {
            throw new InvalidWidgetException('Canvas: ops must be a list of operations');
        }
        if (count($ops) > Check::MAX_CANVAS_OPS) {
            throw new InvalidWidgetException('Canvas: ops has more than ' . Check::MAX_CANVAS_OPS . ' operations');
        }
        $this->ops = $ops;
    }

    public function type(): string
    {
        return 'canvas';
    }

    public function role(): Role
    {
        return Role::Canvas;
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
        return ['width' => $this->width, 'height' => $this->height, 'ops' => $this->ops, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return [];
    }
}
