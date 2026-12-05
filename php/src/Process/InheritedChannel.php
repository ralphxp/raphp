<?php

declare(strict_types=1);

namespace Raphp\Process;

use Raphp\Ipc\Transport\StreamTransport;

/**
 * The worker's side of the channel: the socket its master handed over as descriptor 3, or, when the master said so
 * in the environment (Windows, {@see LoopbackChannel}), a loopback connection to the master that starts with the
 * one-time token.
 */
final class InheritedChannel
{
    private const int TYPE_MASK = 0o170000;

    private const int TYPE_SOCKET = 0o140000;

    /**
     * Opens descriptor 3 as a {@see StreamTransport}. PHP duplicates the descriptor, so the
     * original stays open in this process until it ends.
     *
     * @throws SpawnException when there is no descriptor 3, or it is not a socket: this process was not started by a Raphp master
     */
    public function open(int $descriptor = 3): StreamTransport
    {
        $address = getenv(LoopbackChannel::ADDRESS_VARIABLE);
        if (is_string($address) && $address !== '') {
            return self::connect($address, (string) getenv(LoopbackChannel::TOKEN_VARIABLE));
        }

        $stream = @fopen("php://fd/{$descriptor}", 'r+');
        if ($stream === false) {
            throw new SpawnException("there is no channel on descriptor {$descriptor}: this process was not started by a Raphp master");
        }

        // Descriptor 3 can be something else in a process that was not started by a master (PHP's own
        // handle on the script file, for one), and opening it would then succeed.
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & self::TYPE_MASK) !== self::TYPE_SOCKET) {
            fclose($stream);

            throw new SpawnException("descriptor {$descriptor} is not a socket: this process was not started by a Raphp master");
        }

        return StreamTransport::fromResource($stream);
    }

    /**
     * @throws SpawnException when the master cannot be reached
     */
    private static function connect(string $address, string $token): StreamTransport
    {
        // Not for this process's own children: they get channels of their own.
        putenv(LoopbackChannel::ADDRESS_VARIABLE);
        putenv(LoopbackChannel::TOKEN_VARIABLE);
        unset($_ENV[LoopbackChannel::TOKEN_VARIABLE], $_SERVER[LoopbackChannel::TOKEN_VARIABLE]);

        if (preg_match('/\A127\.0\.0\.1:\d{1,5}\z/', $address) !== 1) {
            throw new SpawnException("the master's address \"{$address}\" is not a loopback port");
        }
        $stream = @stream_socket_client("tcp://{$address}", $code, $message, 10.0);
        if ($stream === false) {
            throw new SpawnException("could not connect to the master at {$address}: {$message}");
        }
        if (@fwrite($stream, $token . "\n") !== strlen($token) + 1) {
            fclose($stream);

            throw new SpawnException('could not send the token to the master');
        }

        return StreamTransport::fromResource($stream);
    }
}
