<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Amp\Websocket\WebsocketClient;
use Amp\Websocket\WebsocketCloseCode;
use InvalidArgumentException;

use function Raphp\Async\async;

use SplQueue;
use Throwable;

/**
 * Sends messages to many WebSocket connections without letting a slow one hold up the others or the server's memory.
 *
 * Each connection has its own queue, sent in order by its own fiber. A connection whose queue (the message being
 * written included) would pass `queueBytes` is closed with 1008 ("the client did not keep up") and dropped, and its
 * queue with it. A closed connection is dropped by itself.
 *
 * Amp's own WebsocketClientGateway queues without a limit: a client that stops reading makes it hold every message
 * sent to it (F81).
 */
final class Broadcaster
{
    /** @var array<int, array{client: WebsocketClient, queue: SplQueue<array{string, bool}>, bytes: int, sending: bool}> */
    private array $clients = [];

    public function __construct(public readonly int $queueBytes = 4 * 1024 * 1024)
    {
        if ($queueBytes < 1) {
            throw new InvalidArgumentException('Broadcaster: queueBytes must be at least 1');
        }
    }

    public function add(WebsocketClient $client): void
    {
        $id = $client->getId();
        if (isset($this->clients[$id]) || $client->isClosed()) {
            return;
        }
        /** @var SplQueue<array{string, bool}> $queue */
        $queue = new SplQueue();
        $this->clients[$id] = ['client' => $client, 'queue' => $queue, 'bytes' => 0, 'sending' => false];
        $client->onClose(function (int $id): void {
            unset($this->clients[$id]);
        });
    }

    /**
     * Queues a text message for every connection but those excepted; returns how many it was queued for.
     *
     * @param list<int> $except connection ids
     */
    public function sendText(string $data, array $except = []): int
    {
        return $this->send($data, false, $except);
    }

    /** @param list<int> $except connection ids */
    public function sendBinary(string $data, array $except = []): int
    {
        return $this->send($data, true, $except);
    }

    /** The bytes held for one connection, the message being written included; 0 for one not here. */
    public function queuedBytes(int $clientId): int
    {
        return $this->clients[$clientId]['bytes'] ?? 0;
    }

    /** @return list<int> the connections held, in the order added */
    public function clientIds(): array
    {
        return array_keys($this->clients);
    }

    public function count(): int
    {
        return count($this->clients);
    }

    /** @param list<int> $except */
    private function send(string $data, bool $binary, array $except): int
    {
        $skip = array_flip($except);
        $queued = 0;
        foreach (array_keys($this->clients) as $id) {
            if (isset($skip[$id])) { // nothing here suspends, so no client goes away during the loop
                continue;
            }
            if ($this->clients[$id]['bytes'] + strlen($data) > $this->queueBytes) {
                $this->drop($id);

                continue;
            }
            $this->clients[$id]['queue']->enqueue([$data, $binary]);
            $this->clients[$id]['bytes'] += strlen($data);
            ++$queued;
            if (!$this->clients[$id]['sending']) {
                $this->clients[$id]['sending'] = true;
                async(fn() => $this->drain($id))->ignore();
            }
        }

        return $queued;
    }

    private function drain(int $id): void
    {
        while (isset($this->clients[$id]) && !$this->clients[$id]['queue']->isEmpty()) {
            $entry = $this->clients[$id];
            [$data, $binary] = $entry['queue']->dequeue();
            try {
                $binary ? $entry['client']->sendBinary($data) : $entry['client']->sendText($data);
            } catch (Throwable) {
                unset($this->clients[$id]); // closed while writing; Amp has closed it

                return;
            }
            if ($this->holds($id)) {
                $this->clients[$id]['bytes'] -= strlen($data);
            }
        }
        if ($this->holds($id)) {
            $this->clients[$id]['sending'] = false;
        }
    }

    /** Whether a connection is still held: sending suspends, and meanwhile it may have been dropped or closed. */
    private function holds(int $id): bool
    {
        return isset($this->clients[$id]);
    }

    private function drop(int $id): void
    {
        $client = $this->clients[$id]['client'];
        unset($this->clients[$id]);
        // close() waits for the peer's close frame (closeSeconds); nobody here waits for it.
        async(static fn() => $client->close(WebsocketCloseCode::POLICY_VIOLATION, 'the client did not keep up'))->ignore();
    }
}
