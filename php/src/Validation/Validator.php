<?php

declare(strict_types=1);

namespace Raphp\Validation;

/**
 * Checks input against a set of {@see Field}s (plan P9.3) and reports every error at once. The input is an array: a
 * form's `toArray()`, or decoded JSON. Only the fields you list come out; anything else the client sent is dropped.
 *
 * ```php
 * $validator = new Validator([
 *     'name' => Field::string()->required()->trim()->length(max: 100),
 *     'email' => Field::string()->required()->email(),
 *     'age' => Field::integer()->range(min: 0, max: 150),
 * ]);
 * $result = $validator->validate($form->toArray());
 * if (!$result->valid()) {
 *     return $result->response();   // 422 with every error, as JSON
 * }
 * $values = $result->values();      // ['name' => 'Ada', 'email' => '...', 'age' => 36]: converted, trimmed
 * ```
 */
final readonly class Validator
{
    /** @param array<string, Field> $fields */
    public function __construct(private array $fields) {}

    /** @param mixed $input an array; anything else fails as a whole */
    public function validate(mixed $input): ValidationResult
    {
        if (!is_array($input)) {
            return new ValidationResult([], ['' => ['must be a group of fields']]);
        }
        $errors = [];
        $values = Field::applyFields($this->fields, $input, '', $errors, new \stdClass());

        return new ValidationResult($errors === [] ? $values : [], $errors);
    }
}
