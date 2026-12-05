<?php

declare(strict_types=1);

namespace Raphp\Process;

use Raphp\Ipc\Transport\StreamTransport;
use Revolt\EventLoop;

/**
 * The worker channel where a socket pair cannot be handed over (Windows, plan P10.13): the master listens on a
 * loopback port; the worker, told the address and a one-time token in its environment
 * ({@see self::ADDRESS_VARIABLE}, {@see self::TOKEN_VARIABLE}), connects and sends the token first. A connection
 * without the right token is closed and the master keeps waiting. The token is 32 random bytes, never on a command
 * line (which other users can list), and the listener closes once its worker is connected.
 */
final class LoopbackChannel
{
    public const string ADDRESS_VARIABLE = 'RAPHP_CHANNEL';

    public const string TOKEN_VARIABLE = 'RAPHP_CHANNEL_TOKEN';

    /** The token as the worker sends it: 64 hexadecimal digits and a line feed. */
    private const int TOKEN_LINE = 65;

    /** How long a connection may take to send its token. */
    private const float TOKEN_TIMEOUT = 2.0;

    /**
     * @param resource $server
     */
    private function __construct(private mixed $server, public readonly string $address, public readonly string $token) {}

    /** @throws SpawnException when no loopback port can be opened */
    public static function open(): self
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        if ($server === false) {
            throw new SpawnException("could not listen on a loopback port for a worker: {$message}");
        }
        stream_set_blocking($server, false);
        $address = stream_socket_get_name($server, false);
        if ($address === false) {
            fclose($server);

            throw new SpawnException('could not tell the loopback port opened for a worker');
        }

        return new self($server, $address, bin2hex(random_bytes(32)));
    }

    /** @return array<string, string> the environment the worker needs to connect */
    public function environment(): array
    {
        return [self::ADDRESS_VARIABLE => $this->address, self::TOKEN_VARIABLE => $this->token];
    }

    /**
     * Waits for the worker to connect with the token.
     *
     * @param \Closure(): bool $alive false once the worker has ended: there is nothing to wait for then
     *
     * @throws SpawnException when the worker ends first or does not connect within `$timeout` seconds
     */
    public function accept(\Closure $alive, float $timeout = 10.0): StreamTransport
    {
        $deadline = hrtime(true) + (int) ($timeout * 1e9);
        while (hrtime(true) < $deadline) {
            if (!self::readable($this->server, 0.1)) {
                if (!$alive()) {
                    throw new SpawnException('the worker ended before it connected to its master');
                }

                continue;
            }
            $connection = @stream_socket_accept($this->server, 0);
            if ($connection === false) {
                continue;
            }
            if ($this->tokenFrom($connection)) {
                return StreamTransport::fromResource($connection);
            }
            fclose($connection);
        }

        throw new SpawnException("the worker did not connect to its master within {$timeout} s");
    }

    public function close(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
    }

    /** @param resource $connection */
    private function tokenFrom(mixed $connection): bool
    {
        stream_set_blocking($connection, false);
        $line = '';
        $deadline = hrtime(true) + (int) (self::TOKEN_TIMEOUT * 1e9);
        while (strlen($line) < self::TOKEN_LINE && hrtime(true) < $deadline) {
            if (!self::readable($connection, 0.1)) {
                continue;
            }
            $piece = fread($connection, self::TOKEN_LINE - strlen($line)); // never past the token: the worker's hello follows
            if ($piece === false || ($piece === '' && feof($connection))) {
                return false;
            }
            $line .= $piece;
        }

        return strlen($line) === self::TOKEN_LINE && hash_equals($this->token . "\n", $line);
    }

    /** @param resource $stream */
    private static function readable(mixed $stream, float $within): bool
    {
        $suspension = EventLoop::getSuspension();
        $watcher = EventLoop::onReadable($stream, static fn() => $suspension->resume(true));
        $timer = EventLoop::delay($within, static fn() => $suspension->resume(false));
        try {
            return $suspension->suspend() === true;
        } finally {
            EventLoop::cancel($watcher);
            EventLoop::cancel($timer);
        }
    }
}
