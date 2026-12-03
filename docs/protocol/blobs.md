# Large payloads: the byte budget and blobs

Plan P8.3, decision D84 (proposed), FRAMEWORK 6.9. A message carries at most 8 MiB and costs about 6 times its size in PHP memory while it passes (F49). For more, send a `Blob`: the bytes go into a memory file and only a reference travels.

## Sending a blob (master to worker)

```php
use Raphp\Rpc\Blob;

$blob = Blob::fromStream($upload, maxBytes: 1 << 30);        // copied a chunk at a time; never held whole
$result = $supervisor->call('importer', 'ingest', ['file' => $blob]);
$blob->close();                                              // or let the object go; keep it until the call returns
```

```php
// in the worker: a parameter typed Blob (attribute handlers) ...
#[RpcMethod('ingest')]
public function ingest(Blob $file): array
{
    $hash = hash_init('sha256');
    foreach ($file->stream() as $chunk) {                    // 1 MiB at a time, the loop gets a turn between chunks
        hash_update($hash, $chunk);
    }

    return ['size' => $file->size(), 'sha256' => hash_final($hash)];
}

// ... or, in a closure handler
$handlers->register('ingest', static fn(RpcRequest $request) => Blob::fromParam($request->params['file'] ?? null)->size());
```

| Call | What it does |
|---|---|
| `Blob::fromString($bytes)` | a blob of these bytes |
| `Blob::fromStream($stream, $maxBytes, $cancellation)` | copies the stream; more than `$maxBytes` is `InvalidArgumentException` |
| `$blob->size()` | its size in bytes |
| `$blob->stream()` | a new `ReadableStream` from the start, 1 MiB per read |
| `$blob->buffer()` | the whole payload as one string (it is then in PHP memory, once) |
| `$blob->close()` | the master lets the memory file go |

## What travels, and what the worker checks

The parameter is `{"$raphp.blob": {"pid": 1234, "fd": 9, "name": "raphp-blob-<16 hex>", "size": 67108864}}`. Before using it the worker checks, and refuses with `E_INVALID_PARAMS` (the parameter's name first) otherwise:

1. the shape and the name (`raphp-blob-` and 16 hexadecimal digits): `not a blob reference`;
2. `pid` is its parent process: `a blob is taken only from the parent process`;
3. `/proc/PID/fd/FD`, once opened, is a **sealed** memory file of that name: `the blob cannot be read: ...` (a number reused by another file after the master closed the blob is refused, never read; P8.4: what is checked is what was opened, and a blob is sealed once made, so neither side, nor any other process, can change it after the check);
4. the file's size is `size`: `the blob is not the size its reference says`.

While reading, a file that ends early or goes on past `size` fails the stream (`StreamException`).

## Limits

- **Master to worker only.** A worker cannot send a blob back (a received blob refuses to be serialised: `LogicException`); a later step if wanted (PROGRESS 3az).
- **Not in a Landlock-restricted worker** (F91): such a worker cannot look into its parent's descriptors. D83 would need the descriptor passed over the socket.
- **Linux x86_64 with ext-ffi**, like `MemoryFile`.
- The bytes count in the system's shared memory (`Shmem` in `/proc/meminfo`), not in `memory_limit` or either process's resident memory (`VmRSS`). Close blobs you no longer need.

## The byte budget

`RpcPeerOptions::outboundBytes` (default 16 MiB, at least 1) bounds the encoded lines waiting to be written, beside `outboundBuffer` (the count). A sender (call, notification, response, progress) waits while the lines waiting hold the budget or more, and encodes its message only when admitted, so the queue holds at most the budget plus one line whatever the number of senders. A line larger than the budget goes once the queue is empty. The read loop's own replies never wait (bounded by count and reserve, as before).

Measured (`docs/BENCHMARKS.md`, section L): the master's PHP peak with 16 echoes of 4 MiB in flight fell from 88 MiB to 44 MiB.
