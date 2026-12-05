<?php

declare(strict_types=1);

namespace Raphp\Tests\Rpc;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Error\InvalidParamsException;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Rpc\Blob;
use Raphp\Rpc\RpcPeerOptions;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Stream\ReadableStream;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\WorkerFixture;

/**
 * Large payloads (plan P8.3): a blob of 64 MiB sent to a real worker beside the message, the references a worker
 * refuses, and many large calls in flight held by the outbound byte budget.
 */
#[Group('slow')]
final class BlobTest extends AsyncTestCase
{
    private const int MIB = 1024 * 1024;

    private ?Supervisor $supervisor = null;

    protected function tearDown(): void
    {
        $this->supervisor?->stop(2.0);
        parent::tearDown();
    }

    public function testA64MibBlobReachesAWorkerWithoutEitherSideHoldingIt(): void
    {
        $supervisor = $this->start();
        $sent = hash_init('sha256');

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $blob = Blob::fromStream(self::generated(64, $sent), 64 * self::MIB);
        $digest = $supervisor->call('blobs', 'blob.digest', ['data' => $blob], timeout: 30.0);
        $growth = memory_get_peak_usage() - $before;

        self::assertIsArray($digest);
        self::assertSame(64 * self::MIB, $digest['size'] ?? null);
        self::assertSame(hash_final($sent), $digest['sha256'] ?? null, 'the worker read exactly what was written');
        self::assertSame(64, $digest['chunks'] ?? null);
        self::assertSame(self::MIB, $digest['largest'] ?? null, 'a chunk at a time');
        self::assertLessThan(4 * self::MIB, $digest['peak_growth'] ?? PHP_INT_MAX, 'the worker never held it whole');
        self::assertLessThan(4 * self::MIB, $growth, sprintf('the master never held it whole (PHP peak growth %.2f MiB for 64 MiB)', $growth / self::MIB));
        $blob->close();
    }

    public function testAClosureHandlerAndSmallBlobs(): void
    {
        $supervisor = $this->start();
        foreach (['', 'x', random_bytes(3 * self::MIB + 17)] as $bytes) {
            $blob = Blob::fromString($bytes);
            self::assertSame(strlen($bytes), $blob->size());
            $digest = $supervisor->call('blobs', 'blob-closure', ['data' => $blob], timeout: 10.0);
            self::assertIsArray($digest);
            self::assertSame(hash('sha256', $bytes), $digest['sha256'] ?? null);
            self::assertSame($bytes, $blob->buffer(), 'the master can read its own blob too');
            $blob->close();
        }
    }

    public function testABlobLetGoIsRefusedEvenWhenItsNumberIsReused(): void
    {
        $supervisor = $this->start();
        $blob = Blob::fromString('first');
        $answer = async(static fn() => $supervisor->call('blobs', 'blob-later', ['data' => $blob, 'wait' => 0.3], timeout: 10.0));
        delay(0.1);   // the worker holds the reference now
        $blob->close();
        $other = Blob::fromString('another file');   // most likely takes the same descriptor number

        $said = $answer->await();
        self::assertIsString($said);
        self::assertStringStartsWith('refused: the blob cannot be read: ', $said);
        self::assertMatchesRegularExpression('/is not the memory file|is not there \(the master let it go\)/', $said); // a memory file, or a blob file off x86_64 Linux (D98)
        $other->close();
    }

    public function testForgedReferencesAreRefused(): void
    {
        $supervisor = $this->start();
        $blob = Blob::fromString('payload');
        $reference = $blob->jsonSerialize()[Blob::MARKER];
        $cases = [
            // Windows cannot tell a worker's parent: a reference to another process finds no blob folder there.
            (PHP_OS_FAMILY === 'Windows' ? 'the blob cannot be read: the blob folder ' : 'a blob is taken only from the parent process') => [...$reference, 'pid' => 1],
            'not a blob reference' => [...$reference, 'name' => '../../etc/passwd'],
            'the blob is not the size its reference says' => [...$reference, 'size' => 8],
            'the blob cannot be read' => [...$reference, 'fd' => 999],
        ];
        foreach ($cases as $expected => $forged) {
            try {
                $supervisor->call('blobs', 'blob.digest', ['data' => [Blob::MARKER => $forged]], timeout: 10.0);
                self::fail("accepted: {$expected}");
            } catch (InvalidParamsException $refused) {
                self::assertStringContainsString("\"data\": {$expected}", $refused->getMessage());
            }
        }
        try {
            $supervisor->call('blobs', 'blob.digest', ['data' => 'a string'], timeout: 10.0);
            self::fail('a string was taken for a blob');
        } catch (InvalidParamsException $refused) {
            self::assertStringContainsString('must be of type', $refused->getMessage());
        }
        $blob->close();
    }

    public function testWhatTheMasterSideRefuses(): void
    {
        try {
            Blob::fromStream(self::generated(3, hash_init('sha256')), 2 * self::MIB);
            self::fail('took more than the limit');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('the stream has more than 2097152 bytes', $refused->getMessage());
        }

        $blob = Blob::fromString('x');
        $blob->close();
        $this->expectException(LogicException::class);
        $blob->jsonSerialize();
    }

    public function testManyLargeCallsInFlightAreBoundByBytesNotByCount(): void
    {
        // Against a measured baseline: the same 16 calls of 2 MiB, with no byte budget and with one of 4 MiB.
        $unbounded = $this->peakGrowthForEchoes(new RpcPeerOptions(outboundBytes: PHP_INT_MAX));
        $bounded = $this->peakGrowthForEchoes(new RpcPeerOptions(outboundBytes: 4 * self::MIB));

        self::assertGreaterThan(24 * self::MIB, $unbounded, sprintf('the baseline holds every line: %.1f MiB', $unbounded / self::MIB));
        $detail = '';
        if ($bounded >= 16 * self::MIB) {
            // F129, open on Windows: does what the master holds follow the budget, or is it a fixed cost elsewhere?
            $smaller = $this->peakGrowthForEchoes(new RpcPeerOptions(outboundBytes: self::MIB));
            $detail = sprintf('; with a budget of 1 MiB: %.1f MiB', $smaller / self::MIB);
        }
        self::assertLessThan(16 * self::MIB, $bounded, sprintf('the budget holds the queue: %.1f MiB against %.1f MiB%s', $bounded / self::MIB, $unbounded / self::MIB, $detail));
    }

    /** The master's PHP peak growth while 16 echo calls of 2 MiB are in flight at once. */
    private function peakGrowthForEchoes(RpcPeerOptions $options): int
    {
        $supervisor = $this->start($options);
        $payload = str_repeat('y', 2 * self::MIB);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $calls = [];
        for ($i = 0; $i < 16; ++$i) {
            $calls[] = async(static fn() => $supervisor->call('blobs', 'echo', ['n' => $i, 'data' => $payload], timeout: 30.0) !== null);
        }
        foreach ($calls as $call) {
            self::assertTrue($call->await());
        }
        $growth = memory_get_peak_usage() - $before;
        $supervisor->stop(2.0);
        $this->supervisor = null;

        return $growth;
    }

    private function start(?RpcPeerOptions $options = null): Supervisor
    {
        $this->supervisor?->stop(2.0);
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
        $supervisor->register(new WorkerDefinition(
            'blobs',
            (new SelfCommand())->resolve(WorkerFixture::script('worker.php')),
            restart: new RestartPolicy(0.02, 0.2, 5, 60.0),
            rpc: $options ?? new RpcPeerOptions(),
        ));
        $supervisor->start();
        $supervisor->awaitReady('blobs');
        $this->supervisor = $supervisor;

        return $supervisor;
    }

    /** `$mebibytes` chunks of 1 MiB of random bytes, each added to `$hash` as it is made. */
    private static function generated(int $mebibytes, \HashContext $hash): ReadableStream
    {
        return new ReadableIterableStream((static function () use ($mebibytes, $hash): \Generator {
            for ($i = 0; $i < $mebibytes; ++$i) {
                $chunk = random_bytes(self::MIB);
                hash_update($hash, $chunk);
                yield $chunk;
            }
        })());
    }
}
