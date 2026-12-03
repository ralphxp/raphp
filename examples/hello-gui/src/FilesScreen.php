<?php

declare(strict_types=1);

namespace Raphp\Examples\HelloGui;

use Raphp\Async\DeferredCancellation;
use Raphp\Error\RequestCancelledException;
use Raphp\Error\RpcException;
use Raphp\Error\WorkerCrashedException;
use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Theme\CurrentTheme;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Row;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;
use Raphp\Ui\WorkerClient;

/**
 * The file scanner of FRAMEWORK 8.2: a folder, Scan, Cancel, progress while a worker walks the folder, the result,
 * and a button that kills the worker to show what a crash looks like.
 *
 * Handlers run concurrently (D65), so the screen guards itself: Scan is disabled while a scan runs.
 *
 * @implements Screen<FilesState>
 */
final class FilesScreen implements Screen
{
    private ?DeferredCancellation $scan = null;

    public function __construct(
        private readonly WorkerClient $files,
        private readonly CurrentTheme $theme,
        private readonly string $startPath,
        private readonly int $paceMs = 0,
    ) {}

    public function initialState(): object
    {
        return new FilesState(path: $this->startPath);
    }

    public function build(ScreenState $state): Widget
    {
        $now = $state->get();
        $space = $this->theme->get()->spacing;

        return new Column(padding: $space->large, gap: $space->medium, children: [
            new Label(text: 'Scan a folder in a worker process'),
            new Row(gap: $space->small, children: [
                new TextInput(
                    value: $now->path,
                    placeholder: 'A folder',
                    enabled: !$now->busy,
                    grow: 1,
                    key: 'path',
                    onChange: static fn(string $text) => $state->update(path: $text),
                    onSubmit: fn(string $text) => $this->scan($state, $text),
                ),
                new Button(label: 'Scan', enabled: !$now->busy, key: 'scan', onClick: fn() => $this->scan($state, $state->get()->path)),
                new Button(label: 'Cancel', enabled: $now->busy, key: 'cancel', onClick: fn() => $this->scan?->cancel()),
            ]),
            new ProgressBar(value: $now->busy ? 0 : ($now->files > 0 ? 1 : 0), indeterminate: $now->busy, key: 'progress'),
            new Label(text: self::counts($now), key: 'counts'),
            new Label(text: $now->busy ? self::shorten($now->current) : '', key: 'current'),
            new Label(text: ($now->failed ? '⚠ ' : '') . $now->status, key: 'status'),
            new Row(gap: $space->small, children: [
                new Button(label: 'Crash the worker', key: 'crash', onClick: fn() => $this->crash($state)),
                new Label(text: $now->workerPid === null ? '' : "Worker process {$now->workerPid}", key: 'pid'),
            ]),
        ]);
    }

    /**
     * Scans `$path` as the Scan button does, and returns when the scan has ended (or failed, or was cancelled): the
     * state then says how. Public for `main.php --scan-once`, which drives the screen without a user (P6.7).
     *
     * @param ScreenState<FilesState> $state
     */
    public function scan(ScreenState $state, string $path): void
    {
        if ($state->get()->busy) {
            return; // a second Enter while scanning: the button is disabled, the field may not be yet
        }
        $this->scan = $scan = new DeferredCancellation();
        $state->update(path: $path, busy: true, files: 0, folders: 0, bytes: 0, current: '', status: 'Scanning...', failed: false);

        try {
            $result = $this->files->call(
                'files.scan',
                ['path' => $path, 'paceMs' => $this->paceMs],
                onProgress: static fn(array $p) => $state->update(
                    files: self::int($p['files'] ?? 0),
                    folders: self::int($p['folders'] ?? 0),
                    bytes: self::int($p['bytes'] ?? 0),
                    current: is_string($p['current'] ?? null) ? $p['current'] : '',
                ),
                cancellation: $scan->getCancellation(),
            );
            $largest = is_array($result) && is_string($result['largest'] ?? null) ? basename($result['largest']) : null;
            $state->update(
                files: self::int(is_array($result) ? $result['files'] ?? 0 : 0),
                folders: self::int(is_array($result) ? $result['folders'] ?? 0 : 0),
                bytes: self::int(is_array($result) ? $result['bytes'] ?? 0 : 0),
                status: sprintf('Done in %.1f s.%s', is_array($result) && is_float($result['seconds'] ?? null) ? $result['seconds'] : 0.0, $largest === null ? '' : " Largest file: {$largest}."),
            );
        } catch (RequestCancelledException) { // our own cancel, as the worker call reports it
            $state->update(status: 'Cancelled. The counts are as far as the scan got.');
        } catch (WorkerCrashedException) {
            $state->update(status: 'The worker crashed in the middle of the scan. It is being restarted: scan again when you like.', failed: true);
        } catch (RpcException $error) {
            $state->update(status: $error->getMessage(), failed: true);
        } finally {
            $this->scan = null;
            $state->update(busy: false);
        }
    }

    /** @param ScreenState<FilesState> $state */
    private function crash(ScreenState $state): void
    {
        try {
            $this->files->call('files.crash');
        } catch (RpcException) {
            // expected: the worker died answering
        }
        if (!$state->get()->busy) {
            $state->update(status: 'The worker was killed. The supervisor is starting a new one...', failed: true);
        }

        try {
            $pid = $this->files->call('files.pid', timeout: 10.0);
            $state->update(workerPid: self::int($pid), status: 'A new worker is running. The window never closed.', failed: false);
        } catch (RpcException $error) {
            $state->update(status: 'No worker came back: ' . $error->getMessage(), failed: true);
        }
    }

    private static function counts(FilesState $now): string
    {
        if ($now->files === 0 && $now->folders === 0) {
            return '';
        }

        return sprintf('%s files in %s folders, %s', number_format($now->files), number_format($now->folders), self::size($now->bytes));
    }

    private static function size(int $bytes): string
    {
        $units = ['bytes', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            ++$unit;
        }

        return $unit === 0 ? "{$bytes} bytes" : sprintf('%.1f %s', $value, $units[$unit]);
    }

    /** A long path cut to its last 60 characters, so the label stays on the screen. */
    private static function shorten(string $path): string
    {
        return mb_strlen($path) > 60 ? '…' . mb_substr($path, -59) : $path;
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
