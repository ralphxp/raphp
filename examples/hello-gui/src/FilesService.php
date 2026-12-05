<?php

declare(strict_types=1);

namespace Raphp\Examples\HelloGui;

use FilesystemIterator;
use Psr\Log\LoggerInterface;
use Raphp\Async\Cancellation;

use function Raphp\Async\delay;

use Raphp\Error\ApplicationException;
use Raphp\Rpc\Attribute\Idempotent;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\ProgressReporter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The worker's side of the example: scanning a folder. It runs in the worker process, so a long scan never stops the
 * window; the master only calls these methods by name.
 */
final readonly class FilesService
{
    /** How often progress is reported, at most (seconds). */
    private const float REPORT_EVERY = 0.1;

    /** How many entries between two turns of the worker's loop, so that a cancel can arrive. */
    private const int YIELD_EVERY = 200;

    public function __construct(private LoggerInterface $logger) {}

    /**
     * Counts the files, folders and bytes below `$path` and finds the largest file. Folders that cannot be read are
     * skipped and counted. `$paceMs` slows the scan down by that much per 100 entries, to make it long enough to
     * watch (the demonstration's `--slow`).
     *
     * @return array{path: string, files: int, folders: int, bytes: int, unreadable: int, largest: ?string, largest_bytes: int, seconds: float}
     *
     * @throws ApplicationException E_APP_NOT_A_FOLDER when the path is not a folder that can be read
     */
    #[RpcMethod('files.scan')]
    public function scan(string $path, int $paceMs = 0, ?ProgressReporter $progress = null, ?Cancellation $cancellation = null): array
    {
        $started = hrtime(true);
        $real = realpath($path);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            throw new ApplicationException('E_APP_NOT_A_FOLDER', "not a folder that can be read: {$path}");
        }

        $files = $folders = $bytes = $unreadable = $entries = 0;
        $largest = null;
        $largestBytes = 0;
        $lastReport = hrtime(true);

        $directories = new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO);
        $walk = new RecursiveIteratorIterator($directories, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);

        /** @var SplFileInfo $entry */
        foreach ($walk as $entry) {
            ++$entries;
            if ($entry->isLink()) {
                // not followed: a link to a parent would never end
            } elseif ($entry->isDir()) {
                ++$folders;
                if (!$entry->isReadable()) {
                    ++$unreadable;
                }
            } elseif ($entry->isFile()) {
                ++$files;
                $size = @$entry->getSize(); // a file can vanish between the listing and the look
                if (is_int($size)) {
                    $bytes += $size;
                    if ($size > $largestBytes) {
                        $largestBytes = $size;
                        $largest = $entry->getPathname();
                    }
                }
            }

            if ($entries % self::YIELD_EVERY === 0) {
                // A turn for the loop, so that a cancel (or a ping) is read; with a pace, a pause.
                delay($paceMs > 0 ? $paceMs * self::YIELD_EVERY / 100_000 : 0, true, $cancellation);
            }
            if ((hrtime(true) - $lastReport) / 1e9 >= self::REPORT_EVERY) {
                $lastReport = hrtime(true);
                $progress?->report(['files' => $files, 'folders' => $folders, 'bytes' => $bytes, 'current' => $entry->getPath()]);
            }
        }

        $seconds = round((hrtime(true) - $started) / 1e9, 3);
        $this->logger->info("files.scan of {$real}: {$files} files, {$folders} folders, {$bytes} bytes in {$seconds} s");

        return ['path' => $real, 'files' => $files, 'folders' => $folders, 'bytes' => $bytes, 'unreadable' => $unreadable, 'largest' => $largest, 'largest_bytes' => $largestBytes, 'seconds' => $seconds];
    }

    /** Which process answers: the crash shows a new one after the restart. */
    #[RpcMethod('files.pid'), Idempotent]
    public function pid(): int
    {
        return self::processId();
    }

    /** Kills this worker on purpose (SIGKILL: no cleanup, no goodbye), as a real crash would. */
    #[RpcMethod('files.crash')]
    public function crash(): never
    {
        $this->logger->warning('files.crash: this worker is about to kill itself');
        if (\function_exists('posix_kill')) {
            posix_kill(self::processId(), SIGKILL);
        }

        exit(137); // Windows has no signals: an exit as abrupt as PHP allows
    }

    /** This process's id, on every system (posix_getpid() is not on Windows). */
    private static function processId(): int
    {
        $pid = getmypid();

        return $pid === false ? 0 : $pid;
    }
}
