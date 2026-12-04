<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** The address record types the resolver asks for. */
enum RecordType: int
{
    case A = 1;
    case AAAA = 28;

    public static function of(string $ip): self
    {
        return str_contains($ip, ':') ? self::AAAA : self::A;
    }
}
