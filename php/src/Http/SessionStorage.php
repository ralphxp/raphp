<?php

declare(strict_types=1);

namespace Raphp\Http;

/**
 * Where {@see Sessions} keeps sessions: {@see MemorySessionStorage} by default, or your own (a database, Redis). The
 * same two methods as Amp's `SessionStorage`, so a storage written for it changes its import only.
 */
interface SessionStorage
{
    /**
     * The values of session `$id`; `[]` when there is none.
     *
     * @return array<array-key, mixed>
     */
    public function read(string $id): array;

    /**
     * Keeps the values of session `$id`; `[]` deletes it.
     *
     * @param array<array-key, mixed> $data
     */
    public function write(string $id, array $data): void;
}
