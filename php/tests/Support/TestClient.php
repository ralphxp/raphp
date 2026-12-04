<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use Raphp\Http\Server\Client;
use Raphp\Socket\InternetAddress;

/** A connection for requests made in tests, from the address given (Raphp's `Client` is a value, not a mock). */
final class TestClient
{
    private static int $id = 0;

    public static function make(string $ip = '192.0.2.10', int $port = 40000): Client
    {
        return new Client(++self::$id, new InternetAddress($ip, $port), new InternetAddress('192.0.2.1', 80));
    }
}
