<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Closure;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Widget\Internal\Check;

/**
 * A one-line text field. The shim edits the text itself as the user types (`docs/protocol/text-input.md`); `value`
 * is what the application last decided the text is, and a render does not overwrite newer typing (P4.6, R15).
 */
final readonly class TextInput implements Widget
{
    /**
     * @param string $value the text, at most 64 KiB of UTF-8 (the shim's property `text`)
     * @param string $placeholder shown while the text is empty
     * @param (Closure(string, UiEvent): mixed)|null $onChange runs when the user changed the text, with the whole text (P4.4)
     * @param (Closure(string, UiEvent): mixed)|null $onSubmit runs on Enter, with the text (P4.4)
     *
     * @throws InvalidWidgetException when a value is out of range
     */
    public function __construct(
        public string $value = '',
        public string $placeholder = '',
        public bool $enabled = true,
        public ?Closure $onChange = null,
        public ?Closure $onSubmit = null,
        public float $grow = 0,
        public ?string $key = null,
        public ?string $accessibleLabel = null,
    ) {
        Check::common('TextInput', $key, $accessibleLabel, $grow);
        Check::text('TextInput', 'value', $value);
        Check::text('TextInput', 'placeholder', $placeholder);
    }

    public function type(): string
    {
        return 'text_input';
    }

    public function role(): Role
    {
        return Role::TextInput;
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
        return ['text' => $this->value, 'placeholder' => $this->placeholder, 'enabled' => $this->enabled, 'grow' => $this->grow];
    }

    public function children(): array
    {
        return [];
    }
}
