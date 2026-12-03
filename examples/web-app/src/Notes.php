<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

/** Notes, kept in memory: id => [owner's id, text]. */
final class Notes
{
    /** @var array<int, array{owner: string, text: string}> */
    private array $notes = [];

    private int $next = 1;

    public function add(string $owner, string $text): int
    {
        $id = $this->next++;
        $this->notes[$id] = ['owner' => $owner, 'text' => $text];

        return $id;
    }

    /** @return array<int, string> id => text, newest first */
    public function of(string $owner): array
    {
        $mine = [];
        foreach ($this->notes as $id => $note) {
            if ($note['owner'] === $owner) {
                $mine[$id] = $note['text'];
            }
        }

        return array_reverse($mine, true);
    }

    public function text(int $id): ?string
    {
        return $this->notes[$id]['text'] ?? null;
    }
}
