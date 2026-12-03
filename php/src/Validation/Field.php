<?php

declare(strict_types=1);

namespace Raphp\Validation;

use Closure;
use InvalidArgumentException;

/**
 * What one field must be (plan P9.3): its type, then rules, chained. Every method returns a new `Field`.
 *
 * ```php
 * Field::string()->required()->trim()->length(max: 100)
 * Field::integer()->range(min: 1, max: 10)->default(1)
 * Field::list(Field::string()->oneOf(['red', 'green']))->length(max: 3)
 * Field::object(['city' => Field::string()->required()])
 * ```
 *
 * A value is **missing** when it is absent, null, or an empty string (what an empty form input sends). A missing
 * value fails `required()`, takes its `default()`, or is left out of the result; no other rule runs on it.
 *
 * Form values are strings, so the types convert what is clearly meant: `"42"` is the integer 42 for `integer()`,
 * `"on"` is true for `boolean()`. Anything else of the wrong type fails.
 */
final readonly class Field
{
    /**
     * @param list<mixed>|null $oneOf
     * @param array<string, Field>|null $fields
     * @param list<string> $schemes
     * @param list<Closure(mixed): ?string> $checks
     * @param array<string, string> $messages
     */
    private function __construct(
        private string $type,
        private bool $required = false,
        private bool $hasDefault = false,
        private mixed $default = null,
        private bool $trim = false,
        private ?int $minLength = null,
        private ?int $maxLength = null,
        private int|float|null $min = null,
        private int|float|null $max = null,
        private ?string $pattern = null,
        private ?array $oneOf = null,
        private ?string $format = null,
        private array $schemes = [],
        private ?Field $items = null,
        private ?array $fields = null,
        private array $checks = [],
        private array $messages = [],
    ) {}

    /** Text: a string of valid UTF-8. */
    public static function string(): self
    {
        return new self('string');
    }

    /** A whole number: an int, or a string of digits with an optional sign (`"-12"`). */
    public static function integer(): self
    {
        return new self('integer');
    }

    /** A number, as a float: an int, a float, or a string such as `"3.5"` or `"1e3"`. */
    public static function number(): self
    {
        return new self('number');
    }

    /** true or false; from a form, `1`/`true`/`on`/`yes` and `0`/`false`/`off`/`no` (in any case). */
    public static function boolean(): self
    {
        return new self('boolean');
    }

    /** A list (`tags[]` in a form, an array in JSON), each item checked by `$items`. */
    public static function list(self $items): self
    {
        return new self('list', items: $items);
    }

    /**
     * A group of named fields (`address[city]` in a form, an object in JSON). Keys not listed are dropped.
     *
     * @param array<string, Field> $fields
     */
    public static function object(array $fields): self
    {
        return new self('object', fields: $fields);
    }

    /** Fails when the value is missing. */
    public function required(): self
    {
        return clone($this, ['required' => true]);
    }

    /** The value to use when it is missing (not checked against the rules). */
    public function default(mixed $value): self
    {
        return clone($this, ['hasDefault' => true, 'default' => $value]);
    }

    /** Strips white space from both ends of a string before anything else; a value of only spaces is then missing. */
    public function trim(): self
    {
        return clone($this, ['trim' => true]);
    }

    /**
     * Characters of a string, or items of a list.
     *
     * @throws InvalidArgumentException when the bounds are negative or crossed
     */
    public function length(?int $min = null, ?int $max = null): self
    {
        if (($min ?? 0) < 0 || ($max ?? 0) < 0 || ($min !== null && $max !== null && $min > $max)) {
            throw new InvalidArgumentException("a length goes from 0 up, with min no larger than max (min {$min}, max {$max})");
        }

        return clone($this, ['minLength' => $min, 'maxLength' => $max]);
    }

    /**
     * The smallest and largest value of a number.
     *
     * @throws InvalidArgumentException when min is larger than max
     */
    public function range(int|float|null $min = null, int|float|null $max = null): self
    {
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException("a range's min ({$min}) is larger than its max ({$max})");
        }

        return clone($this, ['min' => $min, 'max' => $max]);
    }

    /**
     * A regular expression the whole string must match (anchor it: `/\A[a-z]+\z/`).
     *
     * @throws InvalidArgumentException when it is not a valid expression
     */
    public function pattern(string $regex): self
    {
        if (@preg_match($regex, '') === false) {
            throw new InvalidArgumentException("not a valid regular expression: {$regex}");
        }

        return clone($this, ['pattern' => $regex]);
    }

    /** @param list<mixed> $values the allowed values, compared strictly after conversion */
    public function oneOf(array $values): self
    {
        return clone($this, ['oneOf' => $values]);
    }

    /** An e-mail address (as PHP's `FILTER_VALIDATE_EMAIL` reads one). */
    public function email(): self
    {
        return clone($this, ['format' => 'email']);
    }

    /** @param list<string> $schemes the schemes allowed (so `javascript:` is not a link) */
    public function url(array $schemes = ['http', 'https']): self
    {
        return clone($this, ['format' => 'url', 'schemes' => array_map(strtolower(...), $schemes)]);
    }

    /**
     * A rule of your own: the closure gets the converted value and returns an error message, or null when it is fine.
     *
     * @param Closure(mixed): ?string $check
     */
    public function check(Closure $check): self
    {
        return clone($this, ['checks' => [...$this->checks, $check]]);
    }

    /**
     * Your own error messages, by rule: `required`, `type`, `length.min`, `length.max`, `range.min`, `range.max`,
     * `pattern`, `oneOf`, `email`, `url`. `{min}`, `{max}` and `{values}` are filled in.
     *
     * @param array<string, string> $messages
     */
    public function messages(array $messages): self
    {
        return clone($this, ['messages' => [...$this->messages, ...$messages]]);
    }

    /**
     * Checks a value; adds its errors to `$errors` under `$path` and returns the converted value. Missing (no value
     * and no default) is returned as the `$missing` marker.
     *
     * @param array<string, list<string>> $errors
     *
     * @internal for {@see Validator}
     */
    public function apply(mixed $value, string $path, array &$errors, object $missing): mixed
    {
        if ($this->trim && is_string($value)) {
            $value = trim($value);
        }
        if ($value === null || $value === '') {
            if ($this->required) {
                $errors[$path][] = $this->message('required', 'is required');
            }

            return $this->hasDefault ? $this->default : $missing;
        }
        $converted = $this->convert($value);
        if ($converted === null) {
            $errors[$path][] = $this->message('type', match ($this->type) {
                'string' => 'must be text',
                'integer' => 'must be a whole number',
                'number' => 'must be a number',
                'boolean' => 'must be true or false',
                'list' => 'must be a list',
                default => 'must be a group of fields',
            });

            return $missing;
        }
        $value = $converted;
        $before = self::count($errors);
        $this->checkRules($value, $path, $errors);

        if (is_array($value) && $this->items !== null) {
            $items = [];
            foreach ($value as $index => $item) {
                $checked = $this->items->apply($item, "{$path}.{$index}", $errors, $missing);
                if ($checked !== $missing) {
                    $items[] = $checked;
                }
            }
            $value = $items;
        } elseif (is_array($value) && $this->fields !== null) {
            $value = self::applyFields($this->fields, $value, $path, $errors, $missing);
        }
        if (self::count($errors) === $before) {
            // your own rules see only a value that passed every other rule, items and fields included
            foreach ($this->checks as $check) {
                $error = $check($value);
                if ($error !== null) {
                    $errors[$path][] = $error;
                }
            }
        }

        return $value;
    }

    /**
     * @param array<string, Field> $fields
     * @param array<array-key, mixed> $input
     * @param array<string, list<string>> $errors
     *
     * @return array<string, mixed>
     *
     * @internal for {@see Validator}
     */
    public static function applyFields(array $fields, array $input, string $path, array &$errors, object $missing): array
    {
        $values = [];
        foreach ($fields as $name => $field) {
            $checked = $field->apply($input[$name] ?? null, $path === '' ? $name : "{$path}.{$name}", $errors, $missing);
            if ($checked !== $missing) {
                $values[$name] = $checked;
            }
        }

        return $values;
    }

    /** @param array<string, list<string>> $errors */
    private static function count(array $errors): int
    {
        return array_sum(array_map(count(...), $errors));
    }

    /** The value as its type, or null when it is not one. */
    private function convert(mixed $value): mixed
    {
        return match ($this->type) {
            'string' => is_string($value) && mb_check_encoding($value, 'UTF-8') ? $value : null,
            'integer' => match (true) {
                is_int($value) => $value,
                is_string($value) && preg_match('/\A[+-]?\d{1,19}\z/', $value) === 1 => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                default => null,
            },
            'number' => match (true) {
                is_int($value), is_float($value) && is_finite($value) => (float) $value,
                is_string($value) && preg_match('/\A[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?\z/', $value) === 1 && is_finite((float) $value) => (float) $value,
                default => null,
            },
            'boolean' => match (true) {
                is_bool($value) => $value,
                $value === 1, $value === 0 => $value === 1,
                is_string($value) => match (strtolower($value)) {
                    '1', 'true', 'on', 'yes' => true,
                    '0', 'false', 'off', 'no' => false,
                    default => null,
                },
                default => null,
            },
            'list' => is_array($value) && array_is_list($value) ? $value : null,
            default => is_array($value) ? $value : null,
        };
    }

    /** @param array<string, list<string>> $errors */
    private function checkRules(mixed $value, string $path, array &$errors): void
    {
        $length = is_string($value) ? mb_strlen($value) : (is_array($value) ? count($value) : null);
        $unit = is_string($value) ? 'characters' : 'items';
        if ($length !== null && $this->minLength !== null && $length < $this->minLength) {
            $errors[$path][] = $this->message('length.min', "must be at least {min} {$unit} long", ['min' => $this->minLength]);
        }
        if ($length !== null && $this->maxLength !== null && $length > $this->maxLength) {
            $errors[$path][] = $this->message('length.max', "must be at most {max} {$unit} long", ['max' => $this->maxLength]);
        }
        if ((is_int($value) || is_float($value)) && $this->min !== null && $value < $this->min) {
            $errors[$path][] = $this->message('range.min', 'must be at least {min}', ['min' => $this->min]);
        }
        if ((is_int($value) || is_float($value)) && $this->max !== null && $value > $this->max) {
            $errors[$path][] = $this->message('range.max', 'must be at most {max}', ['max' => $this->max]);
        }
        if (is_string($value) && $this->pattern !== null && preg_match($this->pattern, $value) !== 1) {
            $errors[$path][] = $this->message('pattern', 'is not in the expected form');
        }
        if ($this->oneOf !== null && !in_array($value, $this->oneOf, true)) {
            $shown = implode(', ', array_map(static fn(mixed $v): string => is_scalar($v) ? var_export($v, true) : get_debug_type($v), $this->oneOf));
            $errors[$path][] = $this->message('oneOf', 'must be one of {values}', ['values' => $shown]);
        }
        if ($this->format === 'email' && (!is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[$path][] = $this->message('email', 'must be an e-mail address');
        }
        if ($this->format === 'url' && (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), $this->schemes, true))) {
            $errors[$path][] = $this->message('url', 'must be a link starting with {values}', ['values' => implode(' or ', array_map(static fn(string $s): string => "{$s}://", $this->schemes))]);
        }
    }

    /** @param array<string, int|float|string> $fill */
    private function message(string $rule, string $default, array $fill = []): string
    {
        $text = $this->messages[$rule] ?? $default;
        foreach ($fill as $key => $value) {
            $text = str_replace('{' . $key . '}', (string) $value, $text);
        }

        return $text;
    }
}
