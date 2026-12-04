<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Websocket\Client\WebsocketConnection;
use Closure;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Async\Future;
use Raphp\Async\TimeoutCancellation;
use Raphp\Http\HttpClient;
use Raphp\Socket\ClientTlsContext;
use Raphp\WebSocket\WebSocketConnector;
use Throwable;

/**
 * `--self-check`: the program calls its own server over loopback, the way a browser and a script would, and reports
 * what it saw. It needs no network and no other program, so it runs in a bare container (P7.5).
 */
final class SelfCheck
{
    private readonly HttpClient $client;

    /** @var array<string, array{ok: bool, detail: string}> */
    private array $checks = [];

    public function __construct(private readonly string $base, private readonly ?ClientTlsContext $tls = null)
    {
        $this->client = new HttpClient(tls: $tls);
    }

    /** @return array{passed: bool, checks: array<string, array{ok: bool, detail: string}>} */
    public function run(): array
    {
        $feed = null;
        $firstPid = null;

        $this->check('index page', function (): array {
            $r = $this->get('/');
            $body = $r->getBody()->buffer();

            return [$r->getStatus() === 200 && str_contains($body, '<title>'), "{$r->getStatus()}, " . strlen($body) . ' bytes'];
        });
        $this->check('static file', function (): array {
            $r = $this->get('/static/app.js');
            $r->getBody()->buffer();

            return [$r->getStatus() === 200 && str_starts_with((string) $r->getHeader('content-type'), 'text/javascript'), (string) $r->getStatus()];
        });
        $this->check('health', function (): array {
            $r = $this->get('/api/health');

            return [$r->getStatus() === 200 && self::json($r)['ok'] === true, (string) $r->getStatus()];
        });
        $this->check('feed opens', function () use (&$feed): array {
            $feed = (new WebSocketConnector(tls: $this->tls))->connect('ws' . substr($this->base, 4) . '/feed');
            $type = self::message($feed)['type'];

            return [$type === 'hello', 'first message: ' . self::text($type)];
        });
        $this->check('primes in the worker', function () use (&$firstPid): array {
            $r = $this->post('/api/primes', '{"limit": 1000000}');
            $data = self::json($r);
            $firstPid = $data['pid'];

            return [$r->getStatus() === 200 && $data['primes'] === 78_498, "{$r->getStatus()}, primes up to 1,000,000: " . self::text($data['primes'])];
        });
        $this->check('the feed tells of the job', static function () use (&$feed): array {
            if (!$feed instanceof WebsocketConnection) {
                return [false, 'no feed'];
            }
            for ($i = 0; $i < 10; ++$i) {
                $message = self::message($feed);
                if ($message['type'] === 'job') {
                    return [$message['primes'] === 78_498, 'job message received'];
                }
            }

            return [false, 'no job message'];
        });
        $this->check('the server answers while a worker counts', function (): array {
            $job = $this->postLater('/api/primes', '{"limit": 10000000}');
            delay(0.05); // the job has reached the worker
            $started = hrtime(true);
            $health = $this->get('/api/health');
            $health->getBody()->buffer();
            $milliseconds = (hrtime(true) - $started) / 1e6;
            $done = $job->await();
            $data = self::json($done);

            return [
                $health->getStatus() === 200 && $milliseconds < 100 && $done->getStatus() === 200 && $data['primes'] === 664_579,
                sprintf('health in %.1f ms while the worker counted to 10,000,000 (%s ms)', $milliseconds, self::text($data['milliseconds'])),
            ];
        });
        $this->check('bad input', function (): array {
            $statuses = [$this->post('/api/primes', 'not json')->getStatus(), $this->post('/api/primes', '{"limit": 1}')->getStatus()];

            return [$statuses === [400, 422], 'statuses ' . implode(', ', $statuses)];
        });
        $this->check('a worker crash during a request', function (): array {
            $r = $this->post('/api/crash', '');
            $code = self::json($r)['code'];

            return [$r->getStatus() === 503 && $code === 'E_WORKER_CRASHED', "{$r->getStatus()} " . self::text($code)];
        });
        // With one worker (--self-check runs one), the next request waits for the replacement to be ready.
        $this->check('the next request works, in a new worker', function () use (&$firstPid): array {
            $r = $this->post('/api/primes', '{"limit": 1000}');
            $data = self::json($r);

            return [
                $r->getStatus() === 200 && $data['primes'] === 168 && is_int($data['pid']) && $data['pid'] !== $firstPid,
                "{$r->getStatus()}, worker " . self::text($data['pid']) . ' (before the crash: ' . self::text($firstPid) . ')',
            ];
        });

        if ($feed instanceof WebsocketConnection) {
            // Keep reading while closing: a connection with a message left unread stops reading its socket, misses
            // the server's close reply and waits the whole close period (3 s) (F83).
            $reading = async(static function () use ($feed): void {
                while ($feed->receive() !== null) {
                }
            });
            $feed->close();
            $reading->await();
        }

        return ['passed' => !in_array(false, array_column($this->checks, 'ok'), true), 'checks' => $this->checks];
    }

    /** @param Closure(): array{bool, string} $test */
    private function check(string $name, Closure $test): void
    {
        try {
            [$ok, $detail] = $test();
        } catch (Throwable $error) {
            [$ok, $detail] = [false, $error::class . ': ' . $error->getMessage()];
        }
        $this->checks[$name] = ['ok' => $ok, 'detail' => $detail];
    }

    private function get(string $path): Response
    {
        return $this->client->request(new Request($this->base . $path));
    }

    private function post(string $path, string $body): Response
    {
        $request = new Request($this->base . $path, 'POST', $body);
        $request->setHeader('content-type', 'application/json');

        return $this->client->request($request);
    }

    /** @return Future<Response> */
    private function postLater(string $path, string $body): Future
    {
        return async(fn(): Response => $this->post($path, $body));
    }

    /** @return array{ok: mixed, type: mixed, primes: mixed, pid: mixed, code: mixed, milliseconds: mixed} */
    private static function json(Response $response): array
    {
        return self::fields($response->getBody()->buffer());
    }

    /** @return array{ok: mixed, type: mixed, primes: mixed, pid: mixed, code: mixed, milliseconds: mixed} */
    private static function message(WebsocketConnection $connection): array
    {
        return self::fields($connection->receive(new TimeoutCancellation(5.0))?->buffer() ?? '');
    }

    /**
     * The fields the checks read from a JSON object; one that is missing reads as null.
     *
     * @return array{ok: mixed, type: mixed, primes: mixed, pid: mixed, code: mixed, milliseconds: mixed}
     */
    private static function fields(string $json): array
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];

        return [
            'ok' => $data['ok'] ?? null,
            'type' => $data['type'] ?? null,
            'primes' => $data['primes'] ?? null,
            'pid' => $data['pid'] ?? null,
            'code' => $data['code'] ?? null,
            'milliseconds' => $data['milliseconds'] ?? null,
        ];
    }

    private static function text(mixed $value): string
    {
        return (string) json_encode($value);
    }
}
