# `Raphp\Ui\Batch`

Generated from the code; do not edit by hand ([index](README.md)).

## CommandBatcher

`final class Raphp\Ui\Batch\CommandBatcher`

Collects the shim commands queued during one turn of the event loop and sends them as one batch at the end of it
(`docs/protocol/batching.md`).

- **Groups are never split.** `queue()` takes a group, such as the commands of one render, and a group always
  goes whole into one batch: the shim settles focus only after a batch (F70), and a render half applied is a tree
  PHP never asked for.
- **Order is kept.** Groups go out in the order they were queued, each in its own order; when they do not all fit
  in one batch the next batch carries on, in the same flush.
- **Limits.** A batch holds at most `maxCommands` commands and `maxBytes` of JSON (the shim's own limits). A group
  larger than that on its own is refused when queued.
- **Failures are not hidden.** A failed send at the end of a turn goes to `onFailure` if one is given (the
  application, which decides what a dead UI means, D47), otherwise to the event loop's error handler.
- **Every error can be traced.** The shim names a failed command by batch and index; `sent()` turns those into the
  command and the origin given to `queue()`, until the batch is `settled()` (its `batch.done` was read) or it is
  one of more than `remember` batches still unsettled (the oldest is forgotten).

Constants:

- `MAX_COMMANDS = 100000`: The shim's limits (`docs/protocol/shim-commands.md`, Limits).
- `MAX_BYTES = 8388608`

### CommandBatcher::__construct()

```php
public function __construct(
    private readonly Raphp\Ui\Batch\CommandSink $sink,
    private readonly int $maxCommands = self::MAX_COMMANDS,
    private readonly int $maxBytes = self::MAX_BYTES,
    private readonly int $remember = 256,
    private readonly ?Closure $onFailure = NULL,
)
```

- `@param` int $maxCommands at least 1
- `@param` int $maxBytes more than the batch's envelope (40 bytes)
- `@param` int $remember how many unsettled batches to keep for `sent()`, at least 1
- `@param` (Closure(ShimException): void)|null $onFailure who hears of a failed send at the end of a turn; without one it goes to the event loop's error handler
- `@throws` \InvalidArgumentException when a limit is too small to send anything

### CommandBatcher::queue()

```php
public function queue(array $commands, string $origin = ''): void
```

Queues a group of commands to go, whole, in the batch sent at the end of this loop turn. An empty group is
nothing to send.

- `@param` list<array<string, mixed>> $commands
- `@throws` InvalidBatchException when the group alone is over a limit, or cannot be encoded

### CommandBatcher::flush()

```php
public function flush(): array
```

Sends everything queued now, in as few batches as the limits allow, and returns their ids in order. If sending
fails, the groups not yet sent stay queued.

- `@return` list<int>
- `@throws` ShimException when the shim refuses or cannot take a batch

### CommandBatcher::pending()

```php
public function pending(): int
```

How many commands are waiting to be sent.

### CommandBatcher::sent()

```php
public function sent(int $batch, int $index): ?Raphp\Ui\Batch\SentCommand
```

The command an `error` event names by its `batch` and `index`, with the origin it was queued with; null when
the batch is not one this batcher sent, is settled, or was forgotten.

### CommandBatcher::settled()

```php
public function settled(int $batch): void
```

Forgets a batch once its `batch.done` has been read: no `error` event about it can follow.

### CommandBatcher::unsettled()

```php
public function unsettled(): int
```

How many sent batches are not settled yet (at most `remember`).

## CommandSink

`interface Raphp\Ui\Batch\CommandSink`

Where batches of shim commands go: the shim itself (`\Raphp\Ui\Ffi\Shim`), or a stand-in in tests.

### CommandSink::send()

```php
abstract public function send(array $commands): int
```

Sends one batch, in the object form, and returns its id (the one its `error` and `batch.done` events carry).

- `@param` list<array<string, mixed>> $commands
- `@throws` ShimException when the batch could not be sent

## InvalidBatchException

`final class Raphp\Ui\Batch\InvalidBatchException` extends `Raphp\Error\RaphpException`

A group of commands cannot become a batch: it is larger than a batch may be (a group is never split, its commands
must take effect together), or it cannot be encoded as JSON (text that is not UTF-8, a value JSON cannot hold).
Thrown when the group is queued, so the mistake points at whoever queued it.

## SentCommand

`final readonly class Raphp\Ui\Batch\SentCommand`

A command as it was sent: which batch, at which index, what it said, and who queued it. What an `error` event's
`batch` and `index` lead back to.

### SentCommand::__construct()

```php
public function __construct(public int $batch, public int $index, public array $command, public string $origin)
```

- `@param` array<string, mixed> $command
- `@param` string $origin what the batcher was told when the command was queued, such as "window 1 render"
