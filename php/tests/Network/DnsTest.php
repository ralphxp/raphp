<?php

declare(strict_types=1);

namespace Raphp\Tests\Network;

use Amp\Dns\DnsResolver;

use function Amp\Dns\dnsResolver;

use PHPUnit\Framework\Attributes\Group;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Dns\DnsConfig;
use Raphp\Dns\DnsException;
use Raphp\Dns\Internal\AmpResolver;
use Raphp\Dns\ResolvConfLoader;
use Raphp\Dns\Resolver;
use Raphp\Dns\StaticConfigLoader;
use Raphp\Http\HttpClient;
use Raphp\Network\Dns;
use Raphp\Network\NetworkException;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\UdpSocket;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\WebSocket\WebSocketConnector;
use Revolt\EventLoop;

/**
 * Name resolution through `Network` (plan P8.1; Raphp's resolver since P10.3c) against a small nameserver of the
 * test's own on UDP loopback: the loop keeps ticking while an answer takes 300 ms; with no `resolv.conf` the resolver
 * asks the C library's default instead of a blocking lookup (F87); errors, timeouts and cancelling. The resolver's own
 * details are in `Tests\Dns`.
 */
#[Group('slow')]
final class DnsTest extends AsyncTestCase
{
    private const float SLOW = 0.3;

    private ?UdpSocket $nameserver = null;

    /** @var list<string> the names asked, in order */
    private array $asked = [];

    private DnsResolver $previous;

    private string $hosts = '';

    protected function setUp(): void
    {
        parent::setUp();
        new SocketNetwork();   // installs Raphp's resolver, if nothing has yet, before the one to restore is noted
        $this->previous = dnsResolver();
        $this->hosts = sys_get_temp_dir() . '/raphp-hosts-' . bin2hex(random_bytes(6));
        file_put_contents($this->hosts, "127.0.0.1 from-hosts.raphp.test\n::1 from-hosts.raphp.test\n");
        $socket = (new SocketNetwork())->bindUdp('udp://127.0.0.1:0');
        $this->nameserver = $socket;
        async(function () use ($socket): void {
            while (($datagram = $socket->receive()) !== null) {
                [$address, $query] = $datagram;
                async(function () use ($socket, $address, $query): void {
                    $answer = $this->answer($query);
                    if ($answer !== null) {
                        $socket->send($address, $answer);
                    }
                });
            }
        });
    }

    protected function tearDown(): void
    {
        dnsResolver($this->previous);
        $this->nameserver?->close();
        unlink($this->hosts);
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testTheLoopKeepsTickingWhileANameIsResolved(): void
    {
        $network = $this->network();
        $listener = $network->listen('tcp://127.0.0.1:0');
        $address = $listener->getAddress();
        self::assertInstanceOf(\Raphp\Socket\InternetAddress::class, $address);
        $port = $address->getPort();
        $network->resolve('fast.raphp.test');   // the first lookup loads the resolver's classes
        $this->asked = [];

        $started = hrtime(true);
        [$longest, $ticks, $addresses] = self::watchTicks(static fn(): array => $network->resolve('slow.raphp.test'));
        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertSame(['127.0.0.1'], $addresses);
        self::assertGreaterThanOrEqual(self::SLOW, $elapsed, 'the answer took as long as the nameserver made it');
        self::assertLessThan(0.05, $longest, 'no tick waited for the answer');
        self::assertGreaterThan(50, $ticks);

        [$longest] = self::watchTicks(static fn() => $network->connect("tcp://slow-connect.raphp.test:{$port}")->close());
        self::assertLessThan(0.05, $longest, 'a connect by name does not stall either');
        self::assertSame(['slow.raphp.test', 'slow.raphp.test', 'slow-connect.raphp.test', 'slow-connect.raphp.test'], $this->asked, 'A and AAAA, asked over the network');
        $listener->close();
    }

    public function testWithoutResolvConfTheCLibraryDefaultIsAskedInsteadOfABlockingLookup(): void
    {
        $config = (new ResolvConfLoader('/nonexistent/resolv.conf', $this->hosts))->load();
        self::assertSame(['127.0.0.1:53'], $config->nameservers, 'what glibc asks when resolv.conf is missing');

        $resolver = new Resolver(new StaticConfigLoader(new DnsConfig([$this->nameserverAddress()], $config->hosts)));
        self::assertSame(['127.0.0.1', '::1'], array_map(static fn($record): string => $record->value, $resolver->resolve('from-hosts.raphp.test')), 'the hosts file still answers');
        self::assertSame([], $this->asked);
        self::assertSame('127.0.0.1', $resolver->resolve('fast.raphp.test')[0]->value);
        self::assertSame(['fast.raphp.test', 'fast.raphp.test'], $this->asked, 'the nameserver was asked, over the network');
    }

    public function testErrorsTimeoutsAndCancelling(): void
    {
        $network = $this->network();

        self::assertSame(['192.0.2.7'], $network->resolve('192.0.2.7'), 'an address is its own answer');
        self::assertSame(['::1'], $network->resolve('::1'));
        self::assertSame([], $this->asked);

        $cases = [
            'missing.raphp.test' => 'cannot resolve "missing.raphp.test": ',
            'bad name!' => 'cannot resolve "bad name!": ',
            str_repeat('a', 64) . '.test' => 'cannot resolve "' . str_repeat('a', 64) . '.test": ',
        ];
        foreach ($cases as $name => $expected) {
            try {
                $network->resolve($name);
                self::fail("resolved {$name}");
            } catch (NetworkException $refused) {
                self::assertStringStartsWith($expected, $refused->getMessage());
                self::assertInstanceOf(DnsException::class, $refused->getPrevious());
            }
        }

        $started = hrtime(true);
        try {
            $network->resolve('silent.raphp.test', 0.2);
            self::fail('a silent nameserver answered');
        } catch (NetworkException $timedOut) {
            self::assertSame('cannot resolve "silent.raphp.test": no answer within 0.2 s', $timedOut->getMessage());
        }
        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9);

        foreach ([0.0, -1.0, NAN, INF] as $timeout) {
            try {
                $network->resolve('fast.raphp.test', $timeout);
                self::fail("took the timeout {$timeout}");
            } catch (NetworkException $refused) {
                self::assertSame('a resolve timeout must be a positive number of seconds', $refused->getMessage());
            }
        }

        $cancellation = new DeferredCancellation();
        EventLoop::delay(0.05, static fn() => $cancellation->cancel());
        $this->expectException(CancelledException::class);
        $network->resolve('silent-too.raphp.test', 5.0, $cancellation->getCancellation());
    }

    public function testTheResolverIsInstalledOncePerLoopAndAResolverOfYourOwnStays(): void
    {
        new SocketNetwork();
        self::assertInstanceOf(AmpResolver::class, dnsResolver(), 'Amp\'s clients resolve through Raphp\'s resolver');
        self::assertSame(Dns::resolver(), Dns::resolver(), 'one resolver per loop, so one cache');

        $mine = new AmpResolver(new Resolver());
        dnsResolver($mine);
        new SocketNetwork();
        new HttpClient();
        new WebSocketConnector();
        Dns::install();
        self::assertSame($mine, dnsResolver());
    }

    private function network(): SocketNetwork
    {
        return new SocketNetwork(new Resolver(new StaticConfigLoader(new DnsConfig([$this->nameserverAddress()], timeout: 1.0))));
    }

    private function nameserverAddress(): string
    {
        return (string) $this->nameserver?->getAddress();
    }

    /**
     * The nameserver: `slow.*` answers after 300 ms, `fast.*` at once, `silent*` never, anything else does not exist.
     * A queries get 127.0.0.1; AAAA queries an empty answer.
     */
    private function answer(string $query): ?string
    {
        $offset = 12;
        $labels = [];
        while (($length = ord($query[$offset])) !== 0) {
            $labels[] = substr($query, $offset + 1, $length);
            $offset += $length + 1;
        }
        $question = substr($query, 12, $offset + 5 - 12);
        $type = unpack('n', $query, $offset + 1)[1] ?? 0;
        $name = strtolower(implode('.', $labels));
        $this->asked[] = $name;

        if (str_starts_with($name, 'silent')) {
            return null;
        }
        if (str_starts_with($name, 'slow')) {
            delay(self::SLOW);
        }
        $exists = str_starts_with($name, 'slow') || str_starts_with($name, 'fast');
        $answers = $exists && $type === 1 ? "\xC0\x0C" . pack('nnNn', 1, 1, 60, 4) . inet_pton('127.0.0.1') : '';

        return substr($query, 0, 2) . pack('nnnnn', 0x8180 | ($exists ? 0 : 3), 1, $answers === '' ? 0 : 1, 0, 0) . $question . $answers;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return array{float, int, T} the longest gap between ticks in seconds, the number of ticks, the work's result
     */
    private static function watchTicks(\Closure $work): array
    {
        $last = hrtime(true);
        $longest = 0.0;
        $ticks = 0;
        $timer = EventLoop::repeat(0.001, static function () use (&$last, &$longest, &$ticks): void {
            $now = hrtime(true);
            $longest = max($longest, ($now - $last) / 1e9);
            $last = $now;
            ++$ticks;
        });
        try {
            $result = $work();
            delay(0.003);
        } finally {
            EventLoop::cancel($timer);
        }

        return [$longest, $ticks, $result];
    }
}
