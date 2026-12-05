<?php

declare(strict_types=1);

namespace Raphp\Validation;

use Raphp\Http\HttpStatus;
use Raphp\Http\Server\Response;

/** What a {@see Validator} found (plan P9.3): the clean values, or every error by field. */
final readonly class ValidationResult
{
    /**
     * @param array<string, mixed> $values
     * @param array<string, list<string>> $errors
     *
     * @internal made by {@see Validator}
     */
    public function __construct(private array $values, private array $errors) {}

    public function valid(): bool
    {
        return $this->errors === [];
    }

    /**
     * The values of the listed fields, converted to their types; empty when the input is not valid.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Every error, by field path (`email`, `address.city`, `tags.2`; `''` for the input as a whole), each a list of
     * messages such as "is required". The messages do not name the field: show them next to it.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /** The first error of a field, or null: handy when showing a form again. */
    public function error(string $path): ?string
    {
        return $this->errors[$path][0] ?? null;
    }

    /** A `422 Unprocessable Content` response with the errors as JSON: `{"errors": {"email": ["is required"]}}`. */
    public function response(): Response
    {
        return new Response(
            HttpStatus::UNPROCESSABLE_ENTITY,
            ['content-type' => 'application/json; charset=utf-8'],
            json_encode(['errors' => $this->errors], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );
    }
}
