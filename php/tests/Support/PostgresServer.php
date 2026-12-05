<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A private PostgreSQL for the database tests (plan P11.2): `initdb` in a temporary folder, `postgres` listening on a
 * Unix socket there and on no port, durability off; stopped and removed by {@see self::stop()}. The system's own
 * PostgreSQL, if any, is never touched. Tests skip when PostgreSQL is not installed.
 */
final class PostgresServer
{
    /** @var resource|null */
    private $process;

    private function __construct(public readonly string $folder) {}

    /** Skips the test when PostgreSQL is not installed. */
    public static function start(): self
    {
        $bin = self::binaries();
        if ($bin === null || \PHP_OS_FAMILY === 'Windows' || !\extension_loaded('pdo_pgsql')) {
            Assert::markTestSkipped('PostgreSQL (initdb, postgres) or pdo_pgsql is not installed');
        }
        $folder = '/tmp/raphp-pg-' . bin2hex(random_bytes(4)); // short: a socket path is at most 107 bytes
        mkdir($folder, 0o700);
        $server = new self($folder);
        exec(escapeshellarg("{$bin}/initdb") . ' -D ' . escapeshellarg("{$folder}/data") . ' -U raphp --auth=trust -E UTF8 --no-sync 2>&1', $output, $code);
        if ($code !== 0) {
            $server->remove();

            throw new \RuntimeException("initdb failed:\n" . implode("\n", $output));
        }
        $process = proc_open(
            [
                "{$bin}/postgres", '-D', "{$folder}/data", '-k', $folder, '-c', 'listen_addresses=',
                '-c', 'fsync=off', '-c', 'full_page_writes=off', '-c', 'synchronous_commit=off',
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$folder}/server.log", 'a'], 2 => ['file', "{$folder}/server.log", 'a']],
            $pipes,
        );
        if (!\is_resource($process)) {
            $server->remove();

            throw new \RuntimeException('postgres did not start');
        }
        $server->process = $process;
        $deadline = microtime(true) + 15.0;
        while (!$server->accepts()) {
            if (microtime(true) > $deadline) {
                $log = (string) @file_get_contents("{$folder}/server.log");
                $server->stop();

                throw new \RuntimeException("postgres did not accept connections:\n{$log}");
            }
            usleep(50_000);
        }

        return $server;
    }

    public function dsn(): string
    {
        return "pgsql:host={$this->folder};dbname=postgres;user=raphp";
    }

    public function pdo(): \PDO
    {
        return new \PDO($this->dsn(), null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** Ends every connection but the caller's, as a restarted or failed-over server would. */
    public function dropConnections(): void
    {
        $this->pdo()->exec('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE pid <> pg_backend_pid() AND backend_type = \'client backend\'');
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                posix_kill($status['pid'], SIGINT); // fast shutdown
            }
            $deadline = microtime(true) + 10.0;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
                usleep(20_000);
            }
            proc_close($this->process);
            $this->process = null;
        }
        $this->remove();
    }

    private function accepts(): bool
    {
        if (!file_exists("{$this->folder}/.s.PGSQL.5432")) {
            return false;
        }
        try {
            $this->pdo()->query('SELECT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    private function remove(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    private static function binaries(): ?string
    {
        $versions = glob('/usr/lib/postgresql/*/bin');
        $candidates = ['/usr/bin', ...($versions === false ? [] : $versions), '/opt/homebrew/bin', '/usr/local/bin'];
        foreach ($candidates as $folder) {
            if (is_executable("{$folder}/initdb") && is_executable("{$folder}/postgres")) {
                return $folder;
            }
        }

        return null;
    }
}
