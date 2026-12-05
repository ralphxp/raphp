<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use Psr\Log\LoggerInterface;
use Raphp\Async\Cancellation;

use function Raphp\Async\delay;

use Raphp\Rpc\Attribute\Idempotent;
use Raphp\Rpc\Attribute\RpcMethod;

/**
 * The heavy work, done in a worker process so the server's event loop never waits on it: counting the primes up to a
 * limit with a sieve. The master calls these methods by name (`primes.count`, ...).
 */
final readonly class PrimesService
{
    public const int MAX_LIMIT = 20_000_000;

    public function __construct(private LoggerInterface $logger) {}

    /**
     * The number of primes up to `$limit`. CPU work, so after each prime's pass it lets the worker's own loop run: the
     * worker answers the master's heartbeat (one silent for about 6 s is taken as dead) and a cancel is seen.
     *
     * @return array{limit: int, primes: int, largest: int, milliseconds: float, pid: int}
     */
    #[RpcMethod('primes.count'), Idempotent]
    public function count(int $limit, ?Cancellation $cancellation = null): array
    {
        if ($limit < 2 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('limit must be 2 to ' . self::MAX_LIMIT);
        }
        $started = hrtime(true);
        $sieve = str_repeat("\1", $limit + 1);
        $sieve[0] = "\0";
        $sieve[1] = "\0";
        for ($i = 2; $i * $i <= $limit; ++$i) {
            if ($sieve[$i] === "\0") {
                continue;
            }
            for ($multiple = $i * $i; $multiple <= $limit; $multiple += $i) {
                $sieve[$multiple] = "\0";
            }
            delay(0, true, $cancellation);
        }
        $largest = (int) strrpos($sieve, "\1");

        return [
            'limit' => $limit,
            'primes' => substr_count($sieve, "\1"),
            'largest' => $largest,
            'milliseconds' => round((hrtime(true) - $started) / 1e6, 1),
            'pid' => self::processId(),
        ];
    }

    /** Which worker answers: a crashed one is replaced by a new process. */
    #[RpcMethod('primes.pid'), Idempotent]
    public function pid(): int
    {
        return self::processId();
    }

    /** Kills this worker (SIGKILL: no cleanup, no goodbye), as a real crash would. Only reachable with --allow-crash. */
    #[RpcMethod('primes.crash')]
    public function crash(): never
    {
        $this->logger->warning('primes.crash: this worker is about to kill itself');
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
