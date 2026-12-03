# Limits and Large Payloads

Calls between the master and its workers travel as lines of JSON over a socket. This page lists the limits on that
connection, explains the heartbeat that finds a hung worker, and shows how to pass data larger than one message with a
`Blob`.

## The message size limit

One message is at most **8 MiB** of JSON: a call with its parameters, a result, or one progress report.

- A result over the limit fails the call with `E_PAYLOAD_TOO_LARGE` ("the message is larger than the limit of
  8388608 bytes").
- A call whose parameters are over the limit fails the same way in the master, before anything is sent.
- The connection survives both. Only that call fails.

JSON is larger than the data it carries, and PHP needs several times the message size in memory while it decodes one.
For anything big, send a [blob](#sending-big-data-with-a-blob) instead.

## Connection options

Each side of a connection has its own [`RpcPeerOptions`](../api/Rpc.md#rpcpeeroptions). The master's side comes from the worker definition;
the worker's side from the second argument of `WorkerRuntime`:

```php
use Raphp\Rpc\RpcPeerOptions;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Worker\WorkerRuntime;

// master: limits on the calls it sends to this worker
$supervisor->register(new WorkerDefinition('tight', $command, rpc: new RpcPeerOptions(maxInFlight: 1, maxQueuedCalls: 1, pingInterval: 2.0)));

// worker: limits on the calls it handles
exit((new WorkerRuntime($logger, new RpcPeerOptions(maxInbound: 16)))->run($arguments, $handlers));
```

| Option | Default | Meaning | Set it on |
|---|---|---|---|
| `maxInFlight` | 64 | calls this side has sent and not had answered; one more waits | the master |
| `maxQueuedCalls` | 1024 | calls waiting for a free slot; one more fails with `E_WORKER_UNAVAILABLE` | the master |
| `maxInbound` | 256 | calls from the other side handled at once; one more is answered with `E_WORKER_UNAVAILABLE` | the worker |
| `inboundBytes` | 32 MiB | memory the calls being handled may hold once decoded; one more is refused with `E_WORKER_UNAVAILABLE`, unless none is being handled | the worker |
| `outboundBuffer` | 256 | messages waiting to be written; a sender waits when it is full | both |
| `outboundBytes` | 16 MiB | bytes waiting to be written; a sender waits at or over it | both |
| `pingInterval` | null | seconds of silence before a ping; null turns the heartbeat off | the master |
| `missedPings` | 3 | silent intervals before the other side is declared dead | the master |
| `handshakeTimeout` | 5.0 | seconds to wait for the other side's hello | the worker (the master uses the definition's `handshakeTimeout`) |
| `flushTimeout` | 2.0 | seconds a last message gets to leave before the connection closes anyway | both |

A limit below 1, or a timeout of 0 or less, throws `InvalidArgumentException` when you create the options.

## The heartbeat

The master pings a worker after `pingInterval` seconds of silence and declares it dead after `missedPings` silent
intervals. Silence means no bytes at all: a worker in the middle of sending a large result is alive.

A worker declared dead is treated as a crash. Its calls fail with `E_WORKER_CRASHED` ("the peer sent nothing for 3 ping
intervals") and it is restarted. In a test, a method that called `sleep(9)` failed this way after about 7 seconds.

The default definition uses `new RpcPeerOptions(pingInterval: 2.0)`.

> **Warning:** when you pass your own `rpc:` options, the heartbeat is **off** unless you set `pingInterval` yourself.
> In a test, with `rpc: new RpcPeerOptions(maxInFlight: 4)`, the same `sleep(9)` call simply waited 9 seconds, and a
> worker that hangs for ever would never be noticed. Always write `pingInterval: 2.0` (or your own value) in it.

## Sending big data with a blob

To pass more than a message holds, put the bytes in a [`Blob`](../api/Rpc.md#blob). The master writes them into a sealed memory
file, the call carries only a small reference, and the worker reads the file directly. The 8 MiB limit does not apply.

In the worker, give the method a parameter typed `Blob`:

```php
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\Blob;

final class HashService
{
    #[RpcMethod('hash.sha256')]
    public function sha256(Blob $file): array
    {
        $hash = hash_init('sha256');
        foreach ($file->stream() as $chunk) {
            hash_update($hash, $chunk);
        }

        return ['size' => $file->size(), 'sha256' => hash_final($hash)];
    }
}
```

In the master, make the blob, pass it as a parameter, and close it when the call has returned:

```php
use Raphp\Rpc\Blob;

$bytes = str_repeat('xyz', 4 << 20); // 12 MiB: too large for one message
$blob = Blob::fromString($bytes);
try {
    $result = $supervisor->call('hasher', 'hash.sha256', ['file' => $blob]);
} finally {
    $blob->close();
}
```

The result was `size` 12582912 and the same SHA-256 as `hash('sha256', $bytes)` in the master.

| Call | What it does |
|---|---|
| `Blob::fromString($bytes)` | a blob holding these bytes |
| `Blob::fromStream($stream, maxBytes: ...)` | copies an Amp stream a chunk at a time; more than `maxBytes` throws `InvalidArgumentException` |
| `$blob->size()` | the size in bytes |
| `$blob->stream()` | a new stream from the start, 1 MiB per read |
| `$blob->buffer()` | the whole payload as one string, in PHP memory |
| `$blob->close()` | the master lets the memory file go |

`fromStream()` suits uploads and files: `Blob::fromStream($files->openRead($path), maxBytes: 1 << 30)` never holds the
whole file in PHP memory. See [files and paths](filesystem.md).

### Rules for blobs

- **Master to worker only.** A worker cannot send a blob back. A blob that was received, or closed, throws
  `LogicException` ("only an open blob made in this process can be sent") when you try to send it.
- **Keep the blob until the call returns.** The memory file lives as long as the `Blob` object. A worker that reads it
  after the master let it go is refused.
- A value that is not a blob reference, passed to a `Blob` parameter, fails with `E_INVALID_PARAMS`. The worker also
  checks that the reference comes from its own parent process and names the right file and size.
- The bytes count in the system's shared memory, not in PHP's `memory_limit`. Close blobs you no longer need.
- Blobs need Linux on x86_64 with ext-ffi.

> **Warning:** a worker that you restrict with Landlock cannot read blobs. It reads the file through `/proc` of its
> parent process, which Landlock forbids.
