<?php

declare(strict_types=1);

namespace Raphp\Tests\Rpc;

use Closure;
use PHPUnit\Framework\Attributes\Group;

use function Raphp\Async\async;
use function Raphp\Async\await;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;
use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Error\RequestCancelledException;
use Raphp\Error\RequestTimeoutException;
use Raphp\Error\WorkerUnavailableException;
use Raphp\Rpc\RpcPeer;
use Raphp\Rpc\RpcPeerOptions;
use Raphp\Rpc\RpcRequest;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\PeerPair;
use Raphp\Tests\Support\RawConnection;
use Raphp\Tests\Support\Recorder;
use Throwable;

/**
 * Limits and flow control: how many calls run at once, what waits, what fails, and that two
 * peers that send a lot cannot block each other (finding F38).
 */
#[Group('slow')]
final class RpcPeerLimitsTest extends AsyncTestCase
{
    private ?PeerPair $pair = null;

    private ?RawConnection $connection = null;

    protected function tearDown(): void
    {
        $this->pair?->close();
        $this->connection?->close();
        $this->pair = null;
        $this->connection = null;
        parent::tearDown();
    }

    /**
     * @param Closure(): mixed $action
     */
    private function thrownBy(Closure $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $exception) {
            return $exception;
        }

        self::fail('Expected an exception.');
    }

    public function testMoreCallsThanTheLimitAllFinishBecauseTheExtraOnesWait(): void
    {
        $pair = PeerPair::open(clientOptions: new RpcPeerOptions(maxInFlight: 3));
        $this->pair = $pair;
        $pair->serverHandlers->register('work', static function (RpcRequest $request, ?Cancellation $cancellation): string {
            delay(0.03, true, $cancellation);

            return 'done';
        });

        $futures = [];
        for ($number = 0; $number < 12; $number++) {
            $futures[] = async(fn(): mixed => $pair->client->call('work', timeout: 10.0));
        }

        self::assertSame(array_fill(0, 12, 'done'), await($futures));
    }

    public function testTheServerNeverSeesMoreCallsAtOnceThanTheClientLimit(): void
    {
        $pair = PeerPair::open(clientOptions: new RpcPeerOptions(maxInFlight: 3));
        $this->pair = $pair;
        $maximum = 0;
        $active = 0;
        $pair->serverHandlers->register('work', static function (RpcRequest $request, ?Cancellation $cancellation) use (&$active, &$maximum): string {
            ++$active;
            $maximum = max($maximum, $active);
            delay(0.03, true, $cancellation);
            --$active;

            return 'done';
        });

        $futures = [];
        for ($number = 0; $number < 12; $number++) {
            $futures[] = async(fn(): mixed => $pair->client->call('work', timeout: 10.0));
        }

        await($futures);

        self::assertGreaterThan(1, $maximum, 'calls must run concurrently');
        self::assertLessThanOrEqual(3, $maximum, 'the limit must hold');
    }

    public function testACallBeyondTheWaitingLimitFailsAtOnceWithWorkerUnavailable(): void
    {
        $pair = PeerPair::open(clientOptions: new RpcPeerOptions(maxInFlight: 1, maxQueuedCalls: 2));
        $this->pair = $pair;
        $release = new DeferredFuture();
        $pair->serverHandlers->register('hold', static function () use ($release): string {
            $release->getFuture()->await();

            return 'released';
        });

        $running = async(fn(): mixed => $pair->client->call('hold', timeout: 10.0));
        $waitingOne = async(fn(): mixed => $pair->client->call('hold', timeout: 10.0));
        $waitingTwo = async(fn(): mixed => $pair->client->call('hold', timeout: 10.0));
        delay(0.05);

        $error = $this->thrownBy(fn(): mixed => $pair->client->call('hold', timeout: 10.0));
        $release->complete();

        self::assertInstanceOf(WorkerUnavailableException::class, $error);
        self::assertSame(['released', 'released', 'released'], await([$running, $waitingOne, $waitingTwo]));
    }

    public function testACallThatTimesOutWhileWaitingForASlotSendsNothingAndLeaksNoSlot(): void
    {
        $pair = PeerPair::open(clientOptions: new RpcPeerOptions(maxInFlight: 1));
        $this->pair = $pair;
        $release = new DeferredFuture();
        $received = new Recorder();
        $pair->serverHandlers->register('hold', static function () use ($release, $received): string {
            $received->add();
            $release->getFuture()->await();

            return 'released';
        });
        $pair->serverHandlers->register('quick', static function () use ($received): string {
            $received->add();

            return 'quick';
        });

        $first = async(fn(): mixed => $pair->client->call('hold', timeout: 10.0));
        delay(0.03);

        $error = $this->thrownBy(fn(): mixed => $pair->client->call('quick', timeout: 0.05));

        self::assertInstanceOf(RequestTimeoutException::class, $error);
        $release->complete();
        self::assertSame('released', $first->await());
        self::assertSame('quick', $pair->client->call('quick', timeout: 5.0), 'the slot must not have been lost');
        self::assertSame(2, $received->count(), 'the hold call and the last quick call: the quick call that timed out while waiting sent nothing');
    }

    public function testACallWaitingForASlotCanBeCancelled(): void
    {
        $pair = PeerPair::open(clientOptions: new RpcPeerOptions(maxInFlight: 1));
        $this->pair = $pair;
        $release = new DeferredFuture();
        $pair->serverHandlers->register('hold', static function () use ($release): string {
            $release->getFuture()->await();

            return 'released';
        });
        $first = async(fn(): mixed => $pair->client->call('hold', timeout: 10.0));
        delay(0.03);
        $cancel = new DeferredCancellation();
        $second = async(fn(): mixed => $pair->client->call('hold', cancellation: $cancel->getCancellation()));
        delay(0.03);

        $cancel->cancel();
        $error = $this->thrownBy(fn(): mixed => $second->await());
        $release->complete();

        self::assertInstanceOf(RequestCancelledException::class, $error);
        self::assertSame('released', $first->await());
    }

    // ------------------------------------------------------------ flow control

    public function testTwoPeersThatBothSendAGreatDealAtOnceNeverBlockEachOther(): void
    {
        $roomForEveryCall = new RpcPeerOptions(maxQueuedCalls: 4000);
        $pair = PeerPair::open($roomForEveryCall, $roomForEveryCall);
        $this->pair = $pair;
        $answer = str_repeat('a', 600);
        $pair->serverHandlers->register('echo', static fn(): string => $answer);
        $pair->clientHandlers->register('echo', static fn(): string => $answer);

        $futures = [];
        for ($number = 0; $number < 1500; $number++) {
            $futures[] = async(fn(): mixed => $pair->client->call('echo', ['n' => $number], timeout: 20.0));
            $futures[] = async(fn(): mixed => $pair->server->call('echo', ['n' => $number], timeout: 20.0));
        }

        $results = await($futures);

        self::assertSame(array_fill(0, 3000, $answer), array_values($results));
        self::assertSame([], $this->loopErrors);
    }

    public function testWhileTheFarEndStopsReadingTheReaderStillHandlesRequestsAndSendersWait(): void
    {
        $connection = RawConnection::open(new RpcPeerOptions(outboundBuffer: 8));
        $this->connection = $connection;
        $handled = new Recorder();
        $connection->handlers->register('mark', static function () use ($handled): string {
            $handled->add();

            return 'marked';
        });
        $sent = new Recorder();
        $notifier = async(function () use ($connection, $sent): void {
            for ($number = 0; $number < 3000; $number++) {
                $connection->peer->notify('tick', ['n' => $number, 'padding' => str_repeat('p', 100)]);
                $sent->add();
            }
        });
        delay(0.2);

        self::assertLessThan(3000, $sent->count(), 'the sender must wait while nobody reads');
        $connection->raw->send(['id' => 1, 'kind' => 'req', 'method' => 'mark']);
        delay(0.1);
        self::assertSame(1, $handled->count(), 'the read loop must stay responsive while writes are backed up');

        $events = 0;
        $answered = false;
        while ($events < 3000 || !$answered) {
            $message = $connection->raw->receive(10.0);
            self::assertIsArray($message);
            if (($message['kind'] ?? null) === 'evt') {
                ++$events;
            } else {
                $answered = true;
                self::assertSame(['id' => 1, 'kind' => 'res', 'result' => 'marked'], $message);
            }
        }

        $notifier->await();
        self::assertSame(3000, $sent->count());
    }

    // ------------------------------------------------------------ requests that cost memory (P8.4)

    /** About 8 MiB of line that decodes to about 64 MiB: a flat list of four million integers. */
    private static function heavyRequest(int $id, string $method): string
    {
        return '{"kind":"req","id":' . $id . ',"method":"' . $method . '","params":{"a":[' . rtrim(str_repeat('0,', 4_000_000), ',') . ']}}' . "\n";
    }

    public function testRequestsWhoseAnswersWaitDoNotKeepTheirParameters(): void
    {
        // The far end never reads: answers back up, and each request waits to push its answer. No inbound budget
        // here: what is tested is that a handled request lets its parameters go.
        $connection = RawConnection::open(new RpcPeerOptions(inboundBytes: PHP_INT_MAX));
        $this->connection = $connection;
        $inbound = new \ReflectionProperty(RpcPeer::class, 'inbound');
        for ($id = 1; $inbound->getValue($connection->peer) === []; ++$id) {
            $connection->raw->sendRaw('{"kind":"req","id":' . $id . ',"method":"nope"}' . "\n");
            if ($id % 50 === 0) {
                delay(0.01);
            }
        }
        delay(0.1);
        $before = memory_get_usage();
        for ($id = 1000; $id < 1005; ++$id) {
            $connection->raw->sendRaw(self::heavyRequest($id, 'nope'));
            delay(0.05);
        }
        delay(0.3);
        $growth = memory_get_usage() - $before;

        self::assertFalse($connection->peer->isClosed());
        self::assertLessThan(48 * 1024 * 1024, $growth, sprintf('five answered requests of 64 MiB each are still held: %.0f MiB', $growth / 1048576));
    }

    public function testRequestsBeingHandledAreBoundByTheMemoryTheyTake(): void
    {
        $connection = RawConnection::open(new RpcPeerOptions(inboundBytes: 32 * 1024 * 1024));
        $this->connection = $connection;
        /** @var DeferredFuture<int> $release */
        $release = new DeferredFuture();
        $connection->handlers->register('slow', static fn(RpcRequest $request): int => $release->getFuture()->await());
        $before = memory_get_usage();
        for ($id = 1; $id <= 5; ++$id) {
            $connection->raw->sendRaw(self::heavyRequest($id, 'slow'));
            delay(0.05);
        }
        delay(0.2);
        $growth = memory_get_usage() - $before;

        $refused = [];
        for ($i = 0; $i < 4; ++$i) {
            $answer = $connection->raw->receive(5.0);
            self::assertIsArray($answer);
            $error = $answer['error'] ?? null;
            $refused[] = [$answer['id'] ?? null, is_array($error) ? ($error['code'] ?? null) : null];
        }
        self::assertSame([[2, 'E_WORKER_UNAVAILABLE'], [3, 'E_WORKER_UNAVAILABLE'], [4, 'E_WORKER_UNAVAILABLE'], [5, 'E_WORKER_UNAVAILABLE']], $refused, 'past the budget a request is refused; the first, alone, is taken');
        self::assertLessThan(120 * 1024 * 1024, $growth, sprintf('held: %.0f MiB', $growth / 1048576));
        $release->complete(7);
        self::assertSame(['id' => 1, 'kind' => 'res', 'result' => 7], $connection->raw->receive(5.0));
    }

    public function testWhatAHandledRequestHeldIsGivenBackToTheBudget(): void
    {
        // One request stays in its handler all along, so the budget applies; twenty of 1 MiB, one after another,
        // hold 20 MiB in all against a budget of 4 MiB, and each must be taken.
        $connection = RawConnection::open(new RpcPeerOptions(inboundBytes: 4 * 1024 * 1024));
        $this->connection = $connection;
        /** @var DeferredFuture<int> $release */
        $release = new DeferredFuture();
        $connection->handlers->register('hold', static fn(RpcRequest $request): int => $release->getFuture()->await());
        $connection->handlers->register('size', static function (RpcRequest $request): int {
            $text = $request->params['s'] ?? null;

            return is_string($text) ? strlen($text) : -1;
        });
        $connection->raw->send(['id' => 1, 'kind' => 'req', 'method' => 'hold']);
        delay(0.05);

        for ($id = 2; $id <= 21; ++$id) {
            $connection->raw->send(['id' => $id, 'kind' => 'req', 'method' => 'size', 'params' => ['s' => str_repeat('x', 1024 * 1024)]]);
            self::assertSame(['id' => $id, 'kind' => 'res', 'result' => 1024 * 1024], $connection->raw->receive(5.0), "request {$id}");
        }
        $release->complete(1);
    }

    public function testAnAnswerToARequestNotYetSentEndsTheConnectionAndNoSlotIsFreedTwice(): void
    {
        // P8.4: ids go up one by one, so a peer that does not read can guess the next one and answer it early.
        $connection = RawConnection::open(new RpcPeerOptions(maxInFlight: 2, outboundBuffer: 1));
        $this->connection = $connection;
        $peer = $connection->peer;
        async(static function () use ($peer): void {
            try {
                while (!$peer->isClosed()) {
                    $peer->notify('fill', ['x' => str_repeat('a', 100_000)]);
                }
            } catch (Throwable) {
            }
        })->ignore();
        delay(0.1);
        $last = (new \ReflectionProperty(RpcPeer::class, 'nextId'))->getValue($peer);
        self::assertIsInt($last);
        $next = $last + 1;
        $call = async(static fn() => $peer->call('anything', [], timeout: 0.2));
        delay(0.02);

        $connection->raw->sendRaw('{"kind":"res","id":' . $next . ',"result":"forged"}' . "\n");
        $failure = $this->thrownBy(static fn() => $call->await());

        self::assertInstanceOf(WorkerUnavailableException::class, $failure, 'the forged answer is not taken');
        self::assertTrue($peer->isClosed());
        self::assertTrue($connection->logs->hasWarningThatPasses(
            static fn(\Raphp\Core\Logging\LogRecord $record): bool => is_string($record->context['problem'] ?? null) && str_contains($record->context['problem'], "request {$next} before it was sent"),
        ));
    }

    // ------------------------------------------------------------ a far end that stops reading

    /**
     * A peer whose writer is stuck (the far end does not read) and whose outbound queue holds one
     * message, which is all it has room for.
     */
    private function stalled(): RawConnection
    {
        $connection = RawConnection::open(new RpcPeerOptions(maxInFlight: 1, outboundBuffer: 1));
        $this->connection = $connection;
        $connection->peer->notify('fill', ['padding' => str_repeat('x', 2_000_000)]);
        delay(0.05);
        $connection->peer->notify('fill2');

        return $connection;
    }

    /**
     * Reads everything the stalled peer has sent so far and returns the methods seen.
     *
     * @return list<string>
     */
    private function drainMethods(RawConnection $connection): array
    {
        $methods = [];
        while (true) {
            try {
                $message = $connection->raw->receive(0.15);
            } catch (CancelledException) {
                return $methods;
            }

            self::assertIsArray($message);
            $method = $message['method'] ?? $message['kind'] ?? '';
            $methods[] = is_string($method) ? $method : '';
        }
    }

    public function testACallThatTimesOutWhileWaitingForRoomToSendSendsNothingAndFreesItsSlot(): void
    {
        $connection = $this->stalled();

        $error = $this->thrownBy(fn(): mixed => $connection->peer->call('never.sent', timeout: 0.1));

        self::assertInstanceOf(RequestTimeoutException::class, $error);
        self::assertSame(['fill', 'fill2'], $this->drainMethods($connection), 'the call that gave up must not have been sent');

        $next = async(fn(): mixed => $connection->peer->call('sent.later', timeout: 5.0));
        $request = $connection->raw->receive();

        self::assertIsArray($request);
        self::assertSame('sent.later', $request['method'] ?? null);
        $connection->raw->send(['id' => $request['id'] ?? 0, 'kind' => 'res', 'result' => 'ok']);
        self::assertSame('ok', $next->await(), 'the slot of the call that gave up must have been freed');
    }

    public function testANotifyWaitingForRoomCanBeCancelledAndIsNeverSent(): void
    {
        $connection = $this->stalled();
        $cancel = new DeferredCancellation();
        $notify = async(fn() => $connection->peer->notify('cancelled', [], $cancel->getCancellation()));
        delay(0.05);

        $cancel->cancel();

        self::assertInstanceOf(CancelledException::class, $this->thrownBy(fn() => $notify->await()));
        self::assertSame(['fill', 'fill2'], $this->drainMethods($connection));
    }

    public function testSendersWaitingForRoomFailWhenTheConnectionClosesInsteadOfHanging(): void
    {
        $connection = $this->stalled();
        $notify = async(fn() => $connection->peer->notify('waiting'));
        $call = async(fn(): mixed => $connection->peer->call('waiting', timeout: 20.0));
        delay(0.05);

        $connection->peer->close();

        self::assertInstanceOf(WorkerUnavailableException::class, $this->thrownBy(fn() => $notify->await()));
        self::assertInstanceOf(WorkerUnavailableException::class, $this->thrownBy(fn(): mixed => $call->await()));
    }

    public function testTheReaderKeepsHandlingRequestsEvenWhenItsAnswersToPingsCannotBeWritten(): void
    {
        $connection = RawConnection::open(new RpcPeerOptions(outboundBuffer: 1));
        $this->connection = $connection;
        $handled = new Recorder();
        $connection->handlers->register('mark', static function () use ($handled): string {
            $handled->add();

            return 'marked';
        });

        for ($ping = 0; $ping < 1500; $ping++) {
            $connection->raw->send(['kind' => 'ping']);
        }

        $connection->raw->send(['id' => 1, 'kind' => 'req', 'method' => 'mark']);
        delay(0.2);

        self::assertSame(1, $handled->count(), 'the reader must never wait for a write to finish');
    }

    public function testNothingAfterAByeInTheSameChunkIsHandled(): void
    {
        $connection = RawConnection::open();
        $this->connection = $connection;
        $handled = new Recorder();
        $connection->handlers->register('mark', static function () use ($handled): string {
            $handled->add();

            return 'marked';
        });

        $connection->raw->sendRaw("{\"kind\":\"bye\",\"reason\":\"done\"}\n{\"id\":1,\"kind\":\"req\",\"method\":\"mark\"}\n");
        delay(0.1);

        self::assertTrue($connection->peer->isClosed());
        self::assertSame(0, $handled->count());
    }

    // ------------------------------------------------------------ a hostile peer that sends and never reads

    public function testAPeerThatFloodsRequestsAndNeverReadsMakesTheConnectionCloseInsteadOfGrowingWithoutEnd(): void
    {
        $connection = RawConnection::open(new RpcPeerOptions(maxInbound: 8, outboundBuffer: 4));
        $this->connection = $connection;
        $handled = new Recorder();
        $connection->handlers->register('echo', static function () use ($handled): string {
            $handled->add();

            // 1 KiB: the socket fills by bytes on every system. Tiny answers filled Linux's buffers by their count
            // alone, and Windows, which counts bytes only, held all 1,500 of them (P10.13).
            return str_repeat('x', 1024);
        });
        $before = memory_get_usage();

        // One request at a time, with the loop getting a turn in between, so handlers finish while the
        // requests keep coming (sent in one burst they would all arrive before any handler ran, and the
        // inbound limit alone would stop them).
        try {
            for ($id = 1; $id <= 1500 && !$connection->peer->isClosed(); $id++) {
                $connection->raw->send(['id' => $id, 'kind' => 'req', 'method' => 'echo']);
                delay(0);
            }
        } catch (Throwable) {
            // the peer closed the connection on us: exactly what is expected
        }

        delay(0.1);

        self::assertTrue($connection->peer->isClosed(), 'a peer that sends without reading must be cut off');
        self::assertLessThan(700, $handled->count(), 'the number of requests accepted must stay bounded (a few hundred fit in the socket, then a few more in the queue)');
        self::assertLessThan(16 * 1024 * 1024, memory_get_usage() - $before);
        self::assertTrue($connection->logs->hasWarningThatContains('does not read what is sent to it'));
    }

    public function testAPeerThatFloodsPingsAndNeverReadsCostsOnePongAtATimeNotOneEach(): void
    {
        $connection = RawConnection::open(new RpcPeerOptions(outboundBuffer: 4));
        $this->connection = $connection;
        $ping = '{"kind":"ping"}' . "\n";

        for ($batch = 0; $batch < 40; $batch++) {
            $connection->raw->sendRaw(str_repeat($ping, 500));
        }

        delay(0.1);

        self::assertFalse($connection->peer->isClosed(), 'pings alone must not get the connection closed');

        $pongs = 0;
        while (true) {
            try {
                $message = $connection->raw->receive(0.2);
            } catch (CancelledException) {
                break;
            }

            if ($message === null) {
                break;
            }

            ++$pongs;
        }

        self::assertGreaterThan(0, $pongs);
        self::assertLessThan(2000, $pongs, '20,000 pings must not cost 20,000 pongs');
    }
}
