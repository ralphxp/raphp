<?php

declare(strict_types=1);

namespace Raphp\Ui\Ffi;

use Psr\Log\LoggerInterface;
use Raphp\Ui\Ffi\Internal\Native;

/**
 * A shim library that has been loaded and checked ({@see Loader}). It starts shims; PHP may start more than
 * one (the tests do), each with its own UI thread, windows and events.
 */
final readonly class Library
{
    /**
     * @internal made by {@see Loader}
     */
    public function __construct(
        private Native $native,
        public AbiVersion $version,
        private LoggerInterface $logger,
    ) {}

    /**
     * How many of the shim's C functions this library has called so far, for all its shims together. Calls happen
     * only when PHP sends, reads events, or asks for the diagnostics: none are needed for a frame (the shim draws
     * and animates on its own), which is what Checkpoint 3 measures with this.
     */
    public function ffiCalls(): int
    {
        return $this->native->calls();
    }

    /**
     * Starts a shim and its UI thread.
     *
     * @param array<string, mixed> $configuration the settings of `raphp_init` (docs/protocol/shim-abi.md): an empty array means the defaults
     *
     * @throws ShimException when the shim does not start (a bad setting, or the UI thread cannot be made)
     */
    public function start(array $configuration = []): Shim
    {
        try {
            $text = $configuration === [] ? '{}' : json_encode($configuration, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ShimException('the shim settings cannot be encoded: ' . $exception->getMessage(), 0, $exception);   // as documented (P8.4)
        }
        $handle = $this->native->init($text);
        if ($handle === null) {
            throw new ShimException('the shim did not start: ' . $this->native->lastError(null));
        }

        return new Shim($this->native, $handle, $this->logger);
    }
}
