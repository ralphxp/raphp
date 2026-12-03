<?php

declare(strict_types=1);

namespace Raphp\Ui\Ffi;

use Closure;
use Psr\Log\LoggerInterface;
use Raphp\Runtime\Libc\LibcException;
use Raphp\Runtime\Libc\MemoryFile;

/**
 * Finds and loads the shim of a packed application (plan P6.5, `docs/build/binary.md`): a phar, or a standalone
 * binary, which is a phar appended to PHP.
 *
 * In order:
 * 1. **Embedded.** The package carries the shim at `shim/lib/libraphp.so` with its sha256 beside it. The bytes are
 *    checked against the sum, put in a memory file and loaded from there: nothing is written to a disk, and the
 *    application stays one file.
 * 2. **Beside it.** When a memory file cannot be made (an old kernel, another architecture), `libraphp.so` next to
 *    the package is used, but only if its sha256 is the embedded one: a different shim is never taken silently. It
 *    is opened once, checked and loaded through that descriptor, so nothing can be put in its place in between.
 * 3. **A bundle** carries only the checksum: `libraphp.so` next to it is read once, checked, and loaded from a memory
 *    file made of the bytes checked (P8.4).
 * 4. With no checksum at all (a package built with `RAPHP_EMBED_SHIM=none`), `libraphp.so` next to the package, as
 *    it is.
 *
 * A shim next to the package is refused when the file or its folder can be changed by other users, or belongs to
 * another user (root excepted): it is code that will run. The checksum lives in the same package as what it checks,
 * so it catches damage and a stray file, not someone who can rewrite the package itself.
 */
final class ShimLocator
{
    public const string EMBEDDED = 'shim/lib/libraphp.so';

    /** Where the last load came from: `memory`, `beside` or null before one. */
    private ?string $source = null;

    /** @var Closure(string, string): MemoryFile */
    private readonly Closure $makeMemoryFile;

    /**
     * @param (Closure(string, string): MemoryFile)|null $makeMemoryFile how a memory file is made (tests replace it)
     */
    public function __construct(
        private readonly Loader $loader,
        private readonly LoggerInterface $logger,
        ?Closure $makeMemoryFile = null,
    ) {
        $this->makeMemoryFile = $makeMemoryFile ?? static fn(string $name, string $bytes): MemoryFile => MemoryFile::create($name, $bytes);
    }

    /**
     * @param string $package the package's root: inside a phar, `phar://...`; the embedded shim is looked for in it
     * @param string $besideDir the real directory the package is in, for a shim next to it
     * @param string $header the shim's C header (it may be inside the package)
     *
     * @throws ShimLoadException when no usable shim is found, saying what was looked for
     */
    public function load(string $package, string $besideDir, string $header): Library
    {
        $embedded = $package . '/' . self::EMBEDDED;
        $beside = rtrim($besideDir, '/') . '/libraphp.so';
        $sumFile = "{$embedded}.sha256";

        if (!is_file($embedded)) {
            if (!is_file($beside)) {
                throw new ShimLoadException("no shim: the package carries none ({$embedded}) and there is none next to it ({$beside})");
            }
            $this->checkPlace($beside);
            $this->source = 'beside';
            if (!is_file($sumFile)) {
                // A package built with RAPHP_EMBED_SHIM=none: the shim beside it is taken as it is, on purpose.
                $this->logger->info('the package carries no checksum of its shim; loading the one beside it unchecked', ['shim' => $beside]);

                return $this->loader->load($beside, $header);
            }
            // A bundle: the shim beside it, read once, must be the one the package was built with (P8.4).
            $sum = $this->sum($sumFile, $embedded);
            $bytes = file_get_contents($beside);
            if ($bytes === false || hash('sha256', $bytes) !== $sum) {
                throw new ShimLoadException("{$beside} is not the shim this package was built with");
            }

            return $this->loadBytes($bytes, $header, fn(LibcException $reason): Library => $this->loadChecked($beside, $sum, $header, $reason));
        }

        $sum = $this->sum($sumFile, $embedded);
        $bytes = file_get_contents($embedded);
        if ($bytes === false) {
            throw new ShimLoadException("the embedded shim {$embedded} or its checksum cannot be read");
        }
        if (hash('sha256', $bytes) !== $sum) {
            throw new ShimLoadException('the embedded shim does not match its checksum: the package is damaged');
        }
        $this->source = 'memory';

        return $this->loadBytes($bytes, $header, function (LibcException $reason) use ($beside, $sum, $header): Library {
            if (!is_file($beside)) {
                throw new ShimLoadException("the shim cannot be loaded from memory ({$reason->getMessage()}), and {$beside} is missing or is not the shim this package was built with", 0, $reason);
            }
            $this->checkPlace($beside);
            $this->source = 'beside';

            return $this->loadChecked($beside, $sum, $header, $reason);
        });
    }

    /**
     * Loads checked bytes from a sealed memory file: what was checked is what is loaded.
     *
     * @param Closure(LibcException): Library $otherwise when no memory file can be made
     */
    private function loadBytes(string $bytes, string $header, Closure $otherwise): Library
    {
        try {
            $memory = ($this->makeMemoryFile)('raphp-shim', $bytes);
        } catch (LibcException $reason) {
            $this->logger->info('the shim cannot be loaded from memory; looking next to the package', ['reason' => $reason->getMessage()]);

            return $otherwise($reason);
        }

        try {
            return $this->loader->load($memory->path(), $header);
        } finally {
            $memory->close(); // the library stays loaded; the descriptor is not needed any more
        }
    }

    /**
     * Without memory files: the file is opened once, its bytes checked through that descriptor, and the library loaded
     * through the same descriptor (`/proc/self/fd/N`), so a file put in its place after the check is never loaded.
     */
    private function loadChecked(string $path, string $sum, string $header, LibcException $reason): Library
    {
        $handle = @fopen($path, 'rb');
        $stat = $handle === false ? false : fstat($handle);
        if ($handle === false || $stat === false) {
            throw new ShimLoadException("the shim cannot be loaded from memory ({$reason->getMessage()}), and {$path} cannot be read", 0, $reason);
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $handle);
            if (hash_final($hash) !== $sum) {
                throw new ShimLoadException("the shim cannot be loaded from memory ({$reason->getMessage()}), and {$path} is missing or is not the shim this package was built with", 0, $reason);
            }

            return $this->loader->load(self::descriptorPath($stat['dev'], $stat['ino'], $path), $header);
        } finally {
            fclose($handle);
        }
    }

    /** `/proc/self/fd/N` of the descriptor open on this file (the same device and inode), held by the caller. */
    private static function descriptorPath(int $device, int $inode, string $path): string
    {
        $entries = scandir('/proc/self/fd');
        foreach ($entries === false ? [] : $entries as $entry) {
            $candidate = "/proc/self/fd/{$entry}";
            $target = ctype_digit($entry) ? @readlink($candidate) : false;
            $stat = $target === false ? false : @stat($candidate);
            if ($stat !== false && $stat['dev'] === $device && $stat['ino'] === $inode && $target === realpath($path)) {
                return $candidate;
            }
        }

        throw new ShimLoadException("{$path} was opened but its descriptor cannot be found");
    }

    /**
     * A shim next to the package is code that will run: refused when someone else could have put it there or could
     * change it (the file, or its folder, writable by others or not owned by this user or root).
     */
    private function checkPlace(string $path): void
    {
        $me = function_exists('posix_geteuid') ? posix_geteuid() : -1;
        foreach ([$path => 'the shim', dirname($path) => 'its folder'] as $where => $what) {
            $stat = @stat($where);
            if ($stat === false) {
                throw new ShimLoadException("{$where} cannot be looked at");
            }
            $sticky = ($stat['mode'] & 0o1000) !== 0 && $what === 'its folder';
            if (($stat['mode'] & 0o022) !== 0 && !$sticky) {
                throw new ShimLoadException("{$where} ({$what}) can be changed by other users: the shim next to the package is not loaded from there");
            }
            if ($stat['uid'] !== $me && $stat['uid'] !== 0) {
                throw new ShimLoadException("{$where} ({$what}) belongs to another user: the shim next to the package is not loaded from there");
            }
        }
    }

    private function sum(string $sumFile, string $embedded): string
    {
        $sum = is_file($sumFile) ? trim((string) file_get_contents($sumFile)) : '';
        if (preg_match('/\A[0-9a-f]{64}\z/', $sum) !== 1) {
            throw new ShimLoadException("the embedded shim {$embedded} or its checksum cannot be read");
        }

        return $sum;
    }

    /** Where the last load came from: `memory` (embedded) or `beside` (a file next to the package); null before. */
    public function source(): ?string
    {
        return $this->source;
    }
}
