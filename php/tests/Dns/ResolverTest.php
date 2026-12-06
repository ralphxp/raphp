<?php

declare(strict_types=1);

namespace Raphp\Tests\Dns;

use Closure;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Dns\DnsConfig;
use Raphp\Dns\DnsException;
use Raphp\Dns\DnsTimeoutException;
use Raphp\Dns\HostsFile;
use Raphp\Dns\Internal\Message;
use Raphp\Dns\Record;
use Raphp\Dns\RecordType;
use Raphp\Dns\ResolvConfLoader;
use Raphp\Dns\Resolver;
use Raphp\Dns\StaticConfigLoader;
use Raphp\Dns\WindowsConfigLoader;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\UdpSocket;
use Raphp\Tests\Support\AsyncTestCase;
use Revolt\EventLoop;

/**
 * Raphp's DNS resolver (plan P10.3c) against nameservers of the test's own, on UDP and TCP loopback. Each nameserver
 * answers through a closure: given the name and type asked and whether it came over TCP, it gives the answer's flags
 * and records, or null for no answer.
 */
final class ResolverTest extends AsyncTestCase
{
    /** @var list<array{UdpSocket, ServerSocket}> */
    private array $servers = [];

    /** @var list<string> "udp|tcp type name" of every question, in order */
    private array $asked = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as [$udp, $tcp]) {
            $udp->close();
            $tcp->close();
        }
        parent::tearDown();
    }

    public function testAddressesBothTypesIpv4FirstAndAnIpIsItsOwnAnswer(): void
    {
        $resolver = $this->resolver($this->server(self::addresses(...)));

        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($resolver->resolve('www.raphp.test')));
        self::assertSame(['2001:db8::1'], self::values($resolver->resolve('www.raphp.test', RecordType::AAAA)));
        self::assertSame(['192.0.2.9'], self::values($resolver->resolve('192.0.2.9')));
        self::assertSame(['::1'], self::values($resolver->resolve('[::1]')));
        self::assertSame(['udp 1 www.raphp.test', 'udp 28 www.raphp.test'], $this->asked, 'the second lookup came from the cache; an IP asks nobody');
        $this->expectException(DnsException::class);
        $resolver->resolve('192.0.2.9', RecordType::AAAA);
    }

    public function testIpv4ComesFirstEvenWhenIpv6AnswersFirst(): void
    {
        $resolver = $this->resolver($this->server(static function (string $name, int $type) {
            if ($type === 1) {
                delay(0.05);
            }

            return self::addresses($name, $type);
        }));

        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($resolver->resolve('www.raphp.test')));
    }

    public function testAnswersAreKeptForTheirTtlAndLookupsInFlightAreShared(): void
    {
        $resolver = $this->resolver($this->server(static function (string $name, int $type) {
            delay(0.05);

            return $type === 1 ? [0, [[1, inet_pton('192.0.2.1'), 1]]] : [0, []];
        }));
        $a = async(static fn(): array => $resolver->resolve('shared.raphp.test'));
        $b = async(static fn(): array => $resolver->resolve('shared.raphp.test'));
        self::assertSame(self::values($a->await()), self::values($b->await()));
        self::assertCount(2, $this->asked, 'two callers at once: one lookup per type');

        $resolver->resolve('shared.raphp.test');
        self::assertCount(2, $this->asked, 'kept for its TTL of 1 s');
        delay(1.05);
        $resolver->resolve('shared.raphp.test');
        self::assertCount(3, $this->asked, 'the address asked again once its TTL is over; the empty IPv6 answer is kept for the negative TTL');
    }

    public function testACutShortAnswerIsAskedAgainOverTcp(): void
    {
        $resolver = $this->resolver($this->server(static fn(string $name, int $type, bool $tcp) => $tcp
            ? [0, $type === 1 ? [[1, inet_pton('192.0.2.77'), 60]] : []]
            : [0x0200, []]));

        self::assertSame(['192.0.2.77'], self::values($resolver->resolve('big.raphp.test')));
        self::assertSame(['tcp 1 big.raphp.test', 'tcp 28 big.raphp.test', 'udp 1 big.raphp.test', 'udp 28 big.raphp.test'], self::sorted($this->asked));
    }

    public function testACnameChainGivesTheAddressesItLeadsTo(): void
    {
        $resolver = $this->resolver($this->server(static fn(string $name, int $type) => [0, $type === 1
            ? [[5, "\x05alias\x05raphp\x04test\x00", 60], [1, inet_pton('192.0.2.5'), 60]]
            : [[5, "\x05alias\x05raphp\x04test\x00", 60]]]));

        self::assertSame(['192.0.2.5'], self::values($resolver->resolve('www.raphp.test')));
    }

    public function testAnAnswerWithAnotherIdIsIgnoredAndTheRealOneTaken(): void
    {
        $resolver = $this->resolver($this->server(self::addresses(...), forgeFirst: true));

        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($resolver->resolve('www.raphp.test')));
    }

    public function testAFailingNameserverIsSkippedAndASilentOneTimesOut(): void
    {
        $failing = $this->server(static fn() => [2, []]);   // SERVFAIL
        $silent = $this->server(static fn() => null);
        $working = $this->server(self::addresses(...));

        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($this->resolver($failing, $silent, $working)->resolve('www.raphp.test')));

        $started = hrtime(true);
        try {
            (new Resolver(new StaticConfigLoader(new DnsConfig([$silent], timeout: 0.1, attempts: 2))))->resolve('www.raphp.test');
            self::fail('a silent nameserver answered');
        } catch (DnsTimeoutException $exception) {
            self::assertStringContainsString('no answer within 0.1 s', $exception->getMessage());
        }
        self::assertGreaterThanOrEqual(0.2, (hrtime(true) - $started) / 1e9, 'two attempts of 0.1 s');

        try {
            $this->resolver($failing)->resolve('www.raphp.test');
            self::fail('SERVFAIL resolved');
        } catch (DnsException $exception) {
            self::assertNotInstanceOf(DnsTimeoutException::class, $exception);
            self::assertStringContainsString('SERVFAIL', $exception->getMessage());
        }
    }

    public function testACancelledLookupLeavesTheSharedOneRunning(): void
    {
        $resolver = $this->resolver($this->server(static function (string $name, int $type) {
            delay(0.1);

            return self::addresses($name, $type);
        }));
        $cancel = new DeferredCancellation();
        EventLoop::delay(0.02, static fn() => $cancel->cancel());
        $other = async(static fn(): array => $resolver->resolve('www.raphp.test'));
        try {
            $resolver->resolve('www.raphp.test', cancellation: $cancel->getCancellation());
            self::fail('not cancelled');
        } catch (CancelledException) {
        }

        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($other->await()), 'the other caller still gets its answer');
    }

    public function testNamesThatDoNotExistOrAreNotValid(): void
    {
        $resolver = $this->resolver($this->server(static fn() => [3, []]));   // NXDOMAIN
        try {
            $resolver->resolve('missing.raphp.test');
            self::fail('resolved');
        } catch (DnsException $exception) {
            self::assertSame('missing.raphp.test has no address', $exception->getMessage());
        }
        $asked = count($this->asked);
        try {
            $resolver->resolve('missing.raphp.test');
        } catch (DnsException) {
        }
        self::assertCount($asked, $this->asked, 'a name that does not exist is remembered for a while');
    }

    public function testNotValidNamesAreRefusedBeforeAnyoneIsAsked(): void
    {
        $resolver = $this->resolver($this->server(self::addresses(...)));
        foreach (['', 'bad name', '-start.test', 'end-.test', 'a..b', str_repeat('a', 64) . '.test', str_repeat('a.', 127) . 'test'] as $bad) {
            try {
                $resolver->resolve($bad);
                self::fail("took {$bad}");
            } catch (DnsException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->asked);
        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($resolver->resolve('Under_Score.Raphp.TEST.')), 'case and a final dot do not matter; "_" is allowed');
    }

    public function testSearchDomainsAndNdots(): void
    {
        $server = $this->server(static fn(string $name, int $type) => $name === 'db.corp.test' ? self::addresses($name, $type) : [3, []]);
        $resolver = new Resolver(new StaticConfigLoader(new DnsConfig([$server], search: ['corp.test'], ndots: 1)));

        self::assertSame(['192.0.2.1', '2001:db8::1'], self::values($resolver->resolve('db')));
        self::assertSame(['udp 1 db.corp.test', 'udp 28 db.corp.test'], self::sorted($this->asked), 'a short name is looked for in the search domain first');
        $this->asked = [];
        try {
            $resolver->resolve('db.other');
        } catch (DnsException) {
        }
        self::assertSame(['udp 1 db.other', 'udp 1 db.other.corp.test'], array_values(array_filter($this->asked(), static fn(string $asked): bool => str_starts_with($asked, 'udp 1 '))), 'as many dots as ndots: as it is first, then searched');
    }

    public function testTheHostsFileAnswersFirst(): void
    {
        $server = $this->server(self::addresses(...));
        $resolver = new Resolver(new StaticConfigLoader(new DnsConfig([$server], HostsFile::parse("10.0.0.1 local.test # a comment\n::1 local.test"))));

        self::assertSame(['10.0.0.1', '::1'], self::values($resolver->resolve('LOCAL.test')));
        self::assertSame(['::1'], self::values($resolver->resolve('local.test', RecordType::AAAA)));
        self::assertSame([], $this->asked);
    }

    public function testLocalhostIsTheLoopbackWithoutAskingANameserver(): void
    {
        $server = $this->server(self::addresses(...));
        $resolver = new Resolver(new StaticConfigLoader(new DnsConfig([$server]))); // no hosts file, as on Windows (F133)

        self::assertSame(['127.0.0.1', '::1'], self::values($resolver->resolve('localhost')));
        self::assertSame(['127.0.0.1', '::1'], self::values($resolver->resolve('LocalHost.')));
        self::assertSame(['::1'], self::values($resolver->resolve('app.localhost', RecordType::AAAA)));
        self::assertSame(['127.0.0.1'], self::values($resolver->resolve('app.localhost', RecordType::A)));
        self::assertSame([], $this->asked, 'never asked of a nameserver (RFC 6761)');

        $pinned = new Resolver(new StaticConfigLoader(new DnsConfig([$server], HostsFile::parse('127.0.0.2 localhost'))));
        self::assertSame(['127.0.0.2'], self::values($pinned->resolve('localhost')), 'the hosts file still answers first');
        $pinned->resolve('notlocalhost');
        self::assertNotSame([], $this->asked, 'a name that only ends in localhost is asked as any other');
    }

    public function testMalformedAnswersAreRefused(): void
    {
        $query = Message::query(7, 'a.test', RecordType::A);
        $header = pack('nnnnnn', 7, 0x8180, 1, 1, 0, 0);
        $question = substr($query, 12);
        foreach ([
            'short' => "\0\7",
            'name cut off' => $header . "\x01a\x04te",
            'pointer loop' => $header . "\xC0\x0C" . pack('nn', 1, 1),
            'record cut off' => $header . $question . "\xC0\x0C" . pack('nnNn', 1, 1, 60, 4) . "\xC0\x00",
        ] as $case => $message) {
            try {
                Message::answer($message, 7, 'a.test', RecordType::A);
                self::fail("took {$case}");
            } catch (DnsException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertNull(Message::answer(pack('nnnnnn', 8, 0x8180, 1, 0, 0, 0) . $question, 7, 'a.test', RecordType::A), 'another id: not ours');
        self::assertNull(Message::answer(pack('nnnnnn', 7, 0x8180, 1, 0, 0, 0) . substr(Message::query(7, 'b.test', RecordType::A), 12), 7, 'a.test', RecordType::A), 'another question');
        self::assertNull(Message::answer(pack('nnnnnn', 7, 0x0100, 1, 0, 0, 0) . $question, 7, 'a.test', RecordType::A), 'a query, not an answer');
    }

    public function testResolvConfWindowsAndHostsFiles(): void
    {
        $config = ResolvConfLoader::parse(<<<'CONF'
            # a comment
            nameserver 192.0.2.53
            nameserver fe80::1%eth0
            nameserver not-an-address
            nameserver 192.0.2.54 ; trailing comment
            nameserver 192.0.2.55
            nameserver 192.0.2.56
            search Corp.Test. other.test
            options timeout:1 attempts:3 ndots:2 rotate
            CONF);
        self::assertSame(['192.0.2.53:53', '[fe80::1]:53', '192.0.2.54:53'], $config->nameservers, 'at most three, as the C library takes');
        self::assertSame(['corp.test', 'other.test'], $config->search);
        self::assertSame(1.0, $config->timeout);
        self::assertSame(3, $config->attempts);
        self::assertSame(2, $config->ndots);
        self::assertSame(['127.0.0.1:53'], ResolvConfLoader::parse('')->nameservers, 'none: the C library\'s default');
        self::assertSame(['last.test'], ResolvConfLoader::parse("search first.test\ndomain last.test")->search, 'the last of search and domain wins');

        self::assertSame(['192.0.2.1:53', '[2001:db8::53]:53'], WindowsConfigLoader::parse("192.0.2.1\r\n2001:db8::53\r\n192.0.2.1\r\n\r\nnot one\r\n")->nameservers);
        self::assertSame(['127.0.0.1:53'], WindowsConfigLoader::parse('')->nameservers);
        self::assertSame(['192.0.2.9:53'], (new WindowsConfigLoader(static fn(): string => "192.0.2.9\n", '/nonexistent/hosts'))->load()->nameservers);

        self::assertSame(['a.test' => ['10.0.0.1', '::1'], 'alias.test' => ['10.0.0.1'], 'd.test' => ['10.0.0.4']], HostsFile::parse("10.0.0.1 a.test alias.test\n::1 A.test.\n10.0.0.1 a.test\nnot-an-ip b.test\n# 10.0.0.2 c.test\n10.0.0.4 d.test # a note"));
        self::assertSame([], HostsFile::load('/nonexistent/hosts'));
    }

    public function testConfigurationsAreChecked(): void
    {
        foreach ([[[]], [['192.0.2.1']], [['192.0.2.1:53'], [], [], 0.0], [['192.0.2.1:53'], [], [], 1.0, 0]] as $arguments) {
            try {
                new DnsConfig(...$arguments);
                self::fail('accepted ' . json_encode($arguments));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A nameserver on UDP and TCP; returns its address.
     *
     * @param Closure(string, int, bool): mixed $answer gives array{int, list<array{int, string, int}>} or null
     */
    private function server(Closure $answer, bool $forgeFirst = false): string
    {
        $network = new SocketNetwork();
        // The same port number on UDP and TCP. TCP first: the system gives a TCP port it allows, where a free UDP port
        // can fall in a range Windows reserves for TCP (20 tries in a row did, F138). The UDP port may be taken by
        // another process, so try again.
        $attempt = 0;
        while (true) {
            ++$attempt;
            $tcp = $network->listen('tcp://127.0.0.1:0');
            $address = $tcp->getAddress();
            self::assertInstanceOf(\Raphp\Socket\InternetAddress::class, $address);
            $port = $address->getPort();
            try {
                $udp = $network->bindUdp("udp://127.0.0.1:{$port}");

                break;
            } catch (\Raphp\Network\NetworkException $taken) {
                $tcp->close();
                if ($attempt === 20) {
                    throw $taken;
                }
            }
        }
        $this->servers[] = [$udp, $tcp];
        $respond = function (string $query, bool $overTcp) use ($answer): ?string {
            [$name, $type, $question] = self::question($query);
            $this->asked[] = ($overTcp ? 'tcp' : 'udp') . " {$type} {$name}";
            $given = $answer($name, $type, $overTcp);
            if ($given === null) {
                return null;
            }
            self::assertIsArray($given);
            [$flags, $records] = $given;
            self::assertIsInt($flags);
            self::assertIsArray($records);
            $body = '';
            foreach ($records as $record) {
                self::assertIsArray($record);
                [$recordType, $data, $ttl] = $record;
                self::assertIsInt($recordType);
                self::assertIsString($data);
                self::assertIsInt($ttl);
                $body .= "\xC0\x0C" . pack('nnNn', $recordType, 1, $ttl, strlen($data)) . $data;
            }

            return substr($query, 0, 2) . pack('nnnnn', 0x8180 | $flags, 1, count($records), 0, 0) . $question . $body;
        };
        async(static function () use ($udp, $respond, $forgeFirst): void {
            while (($datagram = $udp->receive()) !== null) {
                [$from, $query] = $datagram;
                async(static function () use ($udp, $from, $query, $respond, $forgeFirst): void {
                    $reply = $respond($query, false);
                    if ($reply !== null) {
                        if ($forgeFirst) {
                            $udp->send($from, pack('n', (ord($reply[0]) * 256 + ord($reply[1])) ^ 0xFFFF) . substr($reply, 2, 4) . pack('n', 1) . substr($reply, 8) . "\xC0\x0C" . pack('nnNn', 1, 1, 60, 4) . inet_pton('6.6.6.6'));
                        }
                        $udp->send($from, $reply);
                    }
                });
            }
        });
        async(static function () use ($tcp, $respond): void {
            while (($socket = $tcp->accept()) !== null) {
                async(static function () use ($socket, $respond): void {
                    $in = '';
                    while (($chunk = $socket->read()) !== null) {
                        $in .= $chunk;
                        if (strlen($in) >= 2 && strlen($in) >= 2 + ord($in[0]) * 256 + ord($in[1])) {
                            break;
                        }
                    }
                    $reply = $respond(substr($in, 2), true);
                    if ($reply !== null) {
                        $socket->write(pack('n', strlen($reply)) . $reply);
                    }
                    $socket->end();
                });
            }
        });

        return "127.0.0.1:{$port}";
    }

    /**
     * The questions asked so far: a copy, read afresh (PHPStan would otherwise carry an earlier value forward).
     *
     * @return list<string>
     */
    private function asked(): array
    {
        return $this->asked;
    }

    private function resolver(string ...$servers): Resolver
    {
        return new Resolver(new StaticConfigLoader(new DnsConfig(array_values($servers), timeout: 0.5, attempts: 1)));
    }

    /** @return array{int, list<array{int, string, int}>} 192.0.2.1 and 2001:db8::1 */
    private static function addresses(string $name, int $type): array
    {
        return [0, [$type === 1 ? [1, (string) inet_pton('192.0.2.1'), 60] : [28, (string) inet_pton('2001:db8::1'), 60]]];
    }

    /** @return array{string, int, string} the name, the type and the question section */
    private static function question(string $query): array
    {
        $offset = 12;
        $labels = [];
        while (($length = ord($query[$offset])) !== 0) {
            $labels[] = substr($query, $offset + 1, $length);
            $offset += $length + 1;
        }

        return [strtolower(implode('.', $labels)), ord($query[$offset + 1]) * 256 + ord($query[$offset + 2]), substr($query, 12, $offset + 5 - 12)];
    }

    /**
     * @param list<Record> $records
     *
     * @return list<string>
     */
    private static function values(array $records): array
    {
        return array_map(static fn(Record $record): string => $record->value, $records);
    }

    /**
     * @param list<string> $list
     *
     * @return list<string>
     */
    private static function sorted(array $list): array
    {
        sort($list);

        return $list;
    }
}
