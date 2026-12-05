<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

/**
 * A stream that takes any write whole while fewer than BUFFER bytes are held, and nothing once they are: how Winsock
 * treats a non-blocking send to a socket nobody reads.
 */
final class WinsockLikeStream
{
    public const string SCHEME = 'raphp-winsock-like';

    public const int BUFFER = 100_000;

    public static string $taken = '';

    /** @var list<int> */
    public static array $calls = [];

    /** @var list<int> when not empty, the most each call takes in turn (then nothing), whatever the buffer holds */
    public static array $script = [];

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        self::$calls[] = \strlen($data);
        if (self::$script !== []) {
            $most = self::$script[\count(self::$calls) - 1] ?? 0;
            $data = substr($data, 0, $most);
            self::$taken .= $data;

            return \strlen($data);
        }
        if (\strlen(self::$taken) >= self::BUFFER) {
            return 0;
        }
        self::$taken .= $data;

        return \strlen($data);
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }
}
