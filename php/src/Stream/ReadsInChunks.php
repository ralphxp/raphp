<?php

declare(strict_types=1);

namespace Raphp\Stream;

/**
 * Iterating a readable stream gives its chunks, until its end. For classes that implement {@see ReadableStream} and
 * `\IteratorAggregate`.
 */
trait ReadsInChunks
{
    /** @return \Generator<int, string, void, void> */
    public function getIterator(): \Generator
    {
        while (($chunk = $this->read()) !== null) {
            yield $chunk;
        }
    }
}
