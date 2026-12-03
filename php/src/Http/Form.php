<?php

declare(strict_types=1);

namespace Raphp\Http;

/**
 * A form a browser sent (plan P9.3), read by {@see FormReader}: its text fields and its files, by field name. A name
 * may come more than once (`tags=a&tags=b`, or a `<select multiple>`), so each name holds a list.
 */
final readonly class Form
{
    /**
     * @param array<string, list<string>> $fields
     * @param array<string, list<UploadedFile>> $files
     *
     * @internal made by {@see FormReader}
     */
    public function __construct(private array $fields, private array $files = []) {}

    /** The first value sent under `$name`, or null. */
    public function value(string $name): ?string
    {
        return $this->fields[$name][0] ?? null;
    }

    /** @return list<string> every value sent under `$name`, in order */
    public function values(string $name): array
    {
        return $this->fields[$name] ?? [];
    }

    public function has(string $name): bool
    {
        return isset($this->fields[$name]) || isset($this->files[$name]);
    }

    /** The first file sent under `$name`, or null (also when the visitor chose none). */
    public function file(string $name): ?UploadedFile
    {
        return $this->files[$name][0] ?? null;
    }

    /** @return list<UploadedFile> every file sent under `$name` (`<input type="file" multiple>`) */
    public function files(string $name): array
    {
        return $this->files[$name] ?? [];
    }

    /** @return array<string, list<string>> every text field, by name, as sent */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * The text fields as nested arrays, the way PHP's `$_POST` reads names: `name` is a value (the last one sent),
     * `tags[]` adds to a list, `address[city]` is a key of `address`. Ready for a `Validator`. Files are not in it.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        $data = [];
        foreach ($this->fields as $name => $values) {
            $path = self::path($name);
            foreach ($values as $value) {
                self::put($data, $path, $value);
            }
        }

        return $data;
    }

    /**
     * `a[b][]` is `['a', 'b', null]` (null: append). A name that is not well formed is taken whole.
     *
     * @return non-empty-list<string|null>
     */
    private static function path(string $name): array
    {
        if (preg_match('/\A([^\[\]]+)((?:\[[^\[\]]*\]){1,8})\z/', $name, $match) !== 1) {
            return [$name];
        }
        preg_match_all('/\[([^\[\]]*)\]/', $match[2], $keys);
        $path = [$match[1]];
        foreach ($keys[1] as $key) {
            $path[] = $key === '' ? null : $key;
        }

        return $path;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param non-empty-list<string|null> $path
     */
    private static function put(array &$data, array $path, string $value): void
    {
        $key = array_shift($path);
        if ($path === []) {
            if ($key === null) {
                $data[] = $value;
            } else {
                $data[$key] = $value;
            }

            return;
        }
        if ($key === null) {
            $data[] = [];
            $key = array_key_last($data);
        } elseif (!is_array($data[$key] ?? null)) {
            $data[$key] = [];
        }
        $child = $data[$key];
        assert(is_array($child));
        self::put($child, $path, $value);
        $data[$key] = $child;
    }
}
