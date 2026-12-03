# Batching shim commands (PHP), plan P4.3

`Raphp\Ui\Batch\CommandBatcher` stands between whatever produces shim commands (the virtual tree's renders, focus changes, dialogs) and the shim. It sends through a `CommandSink`, which `Raphp\Ui\Ffi\Shim` implements.

## Rules

1. **One batch per loop turn.** `queue()` collects; the first `queue()` of a turn schedules one callback (`EventLoop::defer`) that sends everything queued at the end of the turn. `flush()` sends at once and cancels that callback, so nothing runs afterwards.
2. **A group is never split.** `queue($commands, $origin)` takes a group, such as one render, and a group always goes whole into one batch. The shim settles focus, hover and the pressed button only after a batch (F70), and a render half applied is a tree PHP never asked for.
3. **Order.** Groups go out in the order they were queued, and the commands of a group in their order. Within one flush, when the groups do not all fit in one batch, the next batch carries on with the next group.
4. **Limits.** A batch holds at most 100,000 commands and 8 MiB of JSON, the shim's own limits (`shim-commands.md`). The size is measured exactly as the shim receives it (slashes unescaped), with room for the largest batch id the protocol allows (2^53 - 1). A group that is over a limit on its own, or that cannot be encoded as JSON, is refused **when queued** (`InvalidBatchException`, naming its origin), never when sent.
5. **Errors lead back to their command.** The shim names a failed command by its batch and index (`shim-commands.md`, rule 5). `sent($batch, $index)` returns that command and the origin it was queued with, until `settled($batch)` is called after the batch's `batch.done` (no error about the batch can follow it). At most `remember` unsettled batches are kept (256); the oldest is forgotten first.
6. **Failures are not hidden.** If the shim refuses or cannot take a batch, the exception goes to whoever called `flush()`, or, for the end-of-turn send, to the event loop's error handler: a UI that takes no commands is a fatal error of the UI (D47). The groups not yet sent stay queued.

## Not done

- **What to do after an error** (the tree believes in a command the shim refused) is for the application kernel and event dispatch (P4.4, P4.5).
- Each group is encoded to JSON twice: once when queued, to measure it, and once by the shim binding when sent. The cost was not measured.
- Renders are not merged: two renders of one window in one turn send two groups. Scheduling one render per turn is P4.5's.

## Tests

`php/tests/Ui/Batch/`: the unit tests use a recording sink (turns, packing to the exact command and byte limits, refusals, the ledger, failures). `BadIdBatchGoldenTest` is the second of the three R15 golden tests: a window, a render, a command naming a widget that does not exist and one after it go out in one batch to the real shim; the `error` event's batch and index lead back to that exact command and its origin, the command after it still applies, and the events are pinned in `golden/bad-id-batch.json`.
