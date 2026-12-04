<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** An address a name resolves to, and how many seconds it may be kept. */
final readonly class Record
{
    public function __construct(public string $value, public RecordType $type, public int $ttl) {}
}
