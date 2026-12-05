<?php

declare(strict_types=1);

namespace Raphp\Dns;

use function Raphp\Async\async;
use function Raphp\Async\awaitAll;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\Future;
use Raphp\Async\TimeoutCancellation;
use Raphp\Dns\Internal\Exchange;
use Raphp\Dns\Internal\Message;

/**
 * Resolves names to addresses without ever blocking the event loop: the hosts file first, then the nameservers over
 * UDP (TCP when an answer is cut short), each asked in turn, for the configured time and attempts. Answers are kept for
 * their TTL (at most a day), a name that does not exist for 10 seconds; callers asking the same question at once share
 * one lookup. An IP address is its own answer.
 */
final class Resolver
{
    /** How long a name that does not exist is remembered. */
    public const int NEGATIVE_TTL = 10;

    /** Answers kept at most. */
    private const int CACHE_SIZE = 4096;

    private ?DnsConfig $config = null;

    /** @var array<string, array{float, list<Record>}> "type name" => [expires (hrtime seconds), records] */
    private array $cache = [];

    /** @var array<string, Future<list<Record>>> lookups in flight */
    private array $pending = [];

    public function __construct(private readonly ConfigLoader $loader = new SystemConfigLoader()) {}

    /**
     * The name's addresses: IPv4 first, then IPv6 (or only the type asked for).
     *
     * @return non-empty-list<Record>
     *
     * @throws DnsException when the name is not valid, has no address, or no nameserver answered
     * @throws CancelledException when the cancellation is requested first
     */
    public function resolve(string $name, ?RecordType $type = null, ?Cancellation $cancellation = null): array
    {
        $name = rtrim($name, '.');
        if (filter_var($name, FILTER_VALIDATE_IP) !== false || filter_var(trim($name, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $ip = trim($name, '[]');
            if ($type !== null && RecordType::of($ip) !== $type) {
                throw new DnsException("{$ip} is an address of another type than " . $type->name);
            }

            return [new Record($ip, RecordType::of($ip), 0)];
        }
        self::check($name);
        $name = strtolower($name);
        $config = $this->config ??= $this->loader->load();
        $types = $type === null ? [RecordType::A, RecordType::AAAA] : [$type];

        if (isset($config->hosts[$name])) {
            $records = [];
            foreach ($types as $wanted) {
                foreach ($config->hosts[$name] as $ip) {
                    if (RecordType::of($ip) === $wanted) {
                        $records[] = new Record($ip, $wanted, 0);
                    }
                }
            }
            if ($records !== []) {
                return $records;
            }
        }
        // `localhost` is the loopback, whatever the hosts file says or omits, and is never asked of a nameserver
        // (RFC 6761, 6.3). Windows ships a hosts file with its `localhost` lines commented out and answers the name in
        // its own resolver, so without this a lookup went to the network's nameservers and could wait seconds (F133).
        if ($name === 'localhost' || str_ends_with($name, '.localhost')) {
            $loopback = [RecordType::A->name => '127.0.0.1', RecordType::AAAA->name => '::1'];

            return array_map(static fn(RecordType $wanted): Record => new Record($loopback[$wanted->name], $wanted, 0), $types);
        }

        foreach ($this->candidates($name, $config) as $candidate) {
            $lookups = array_map(fn(RecordType $wanted): Future => $this->lookup($candidate, $wanted, $config), $types);
            [$failures, $found] = awaitAll($lookups, $cancellation);
            ksort($found); // IPv4 first, whichever answered first
            $records = array_merge(...array_values($found));
            if ($records !== []) {
                return $records;
            }
            if ($failures !== []) {
                throw reset($failures);
            }
        }

        throw new DnsException("{$name} has no address" . ($type === null ? '' : " of type {$type->name}"));
    }

    /** Forgets every answer kept, and reads the configuration again at the next lookup. */
    public function reset(): void
    {
        $this->cache = [];
        $this->config = null;
    }

    /** @throws DnsException */
    private static function check(string $name): void
    {
        if ($name === '' || strlen($name) > 253) {
            throw new DnsException('a host name is 1 to 253 characters');
        }
        foreach (explode('.', $name) as $label) {
            if ($label === '' || strlen($label) > 63 || preg_match('/\A[A-Za-z0-9_](?:[A-Za-z0-9_-]*[A-Za-z0-9_])?\z/', $label) !== 1) {
                throw new DnsException('not a valid host name: each part is 1 to 63 letters, digits, "-" or "_", not starting or ending with "-"');
            }
        }
    }

    /** @return list<string> the name, and with the search domains, in the order `ndots` sets */
    private function candidates(string $name, DnsConfig $config): array
    {
        $searched = array_map(static fn(string $domain): string => "{$name}.{$domain}", $config->search);

        return substr_count($name, '.') >= $config->ndots ? [$name, ...$searched] : [...$searched, $name];
    }

    /** @return Future<list<Record>> the records of one type, from the cache, a lookup in flight, or a new one */
    private function lookup(string $name, RecordType $type, DnsConfig $config): Future
    {
        $key = "{$type->value} {$name}";
        $cached = $this->cache[$key] ?? null;
        if ($cached !== null && $cached[0] > hrtime(true) / 1e9) {
            return Future::complete($cached[1]);
        }

        return $this->pending[$key] ??= async(function () use ($key, $name, $type, $config): array {
            try {
                [$records, $ttl] = $this->ask($name, $type, $config);
                if (count($this->cache) >= self::CACHE_SIZE) {
                    unset($this->cache[array_key_first($this->cache)]);
                }
                $this->cache[$key] = [hrtime(true) / 1e9 + $ttl, $records];

                return $records;
            } finally {
                unset($this->pending[$key]);
            }
        });
    }

    /**
     * @return array{list<Record>, int} the records and how long to keep them
     *
     * @throws DnsException when every nameserver failed or none answered in time
     */
    private function ask(string $name, RecordType $type, DnsConfig $config): array
    {
        $errors = [];
        for ($attempt = 0; $attempt < $config->attempts; $attempt++) {
            foreach ($config->nameservers as $nameserver) {
                try {
                    $answer = Exchange::ask($nameserver, $name, $type, new TimeoutCancellation($config->timeout));
                } catch (CancelledException) {
                    $errors[$nameserver] = "no answer within {$config->timeout} s";

                    continue;
                } catch (DnsException $error) {
                    $errors[$nameserver] = $error->getMessage();

                    continue;
                }
                if ($answer['rcode'] === Message::NXDOMAIN) {
                    return [[], self::NEGATIVE_TTL];
                }
                if ($answer['rcode'] === Message::NOERROR) {
                    $ttl = $answer['records'] === [] ? self::NEGATIVE_TTL : min(array_map(static fn(Record $record): int => $record->ttl, $answer['records']));

                    return [$answer['records'], $ttl];
                }
                $errors[$nameserver] = $answer['rcode'] === Message::SERVFAIL ? 'the nameserver failed (SERVFAIL)' : "the nameserver refused (code {$answer['rcode']})";
            }
        }
        $timedOut = array_filter($errors, static fn(string $error): bool => str_starts_with($error, 'no answer within'));
        $summary = implode('; ', array_map(static fn(string $server, string $error): string => "{$server}: {$error}", array_keys($errors), $errors));
        if (count($timedOut) === count($errors)) {
            throw new DnsTimeoutException("no nameserver answered for {$name}: {$summary}");
        }

        throw new DnsException("cannot resolve {$name}: {$summary}");
    }
}
