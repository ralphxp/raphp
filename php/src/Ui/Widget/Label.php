<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Raphp\Ui\Widget\Internal\Check;

/** One line of text. */
final readonly class Label implements Widget
{
    /**
     * @param string $text at most 64 KiB of UTF-8
     *
     * @throws InvalidWidgetException when a value is out of range
     */
    public function __construct(
        public string $text = '',
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('Label', $key, $accessibleLabel, $grow);
        Check::text('Label', 'text', $text);
    }

    public function type(): string
    {
        return 'label';
    }

    public function role(): Role
    {
        return Role::Label;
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
        return ['text' => $this->text, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return [];
    }
}
