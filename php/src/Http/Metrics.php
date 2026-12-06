<?php

declare(strict_types=1);

namespace Raphp\Http;

use Closure;
use InvalidArgumentException;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Socket\InternetAddress;
use Raphp\Supervisor\WorkerState;
use Revolt\EventLoop;
use Throwable;

/**
 * Metrics for Prometheus (plan P11.7): a middleware that counts the requests, and the text Prometheus scrapes.
 *
 * - `http_requests_total{method, route, status}`: the route is the pattern that matched (`/notes/{id}`), or
 *   `(unmatched)`, never the path itself, so that the series stay few; an unusual method is `OTHER`.
 * - `http_request_duration_seconds{method, route}`: a histogram of the time to the answer's head.
 * - `raphp_workers{pool, state}`: the workers' members in each state, when given the workers' states.
 * - `raphp_event_loop_lag_seconds`: a histogram of how late a timer set every half second fires: the time the server
 *   could not answer anything, because some code held the loop.
 * - `raphp_php_memory_bytes`, `process_start_time_seconds`.
 *
 * An application run by `raphp` turns it on with `withMetrics()`. The counts are this process's own.
 */
final class Metrics implements Middleware
{
    /** The default buckets of the request histogram, in seconds. */
    public const array BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    /** The buckets of the event loop's lag, in seconds. */
    private const array LAG_BUCKETS = [0.001, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0];

    private const array METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private const float LAG_EVERY = 0.5;

    /** @var array<string, array{string, string, string, int}> key => method, route, status, count */
    private array $requests = [];

    /** @var array<string, array{string, string}> key => method, route */
    private array $routes = [];

    /** @var array<string, array{list<int>, float, int}> key => bucket counts, sum, count */
    private array $durations = [];

    /** @var array{list<int>, float, int} bucket counts, sum, count */
    private array $lag;

    private ?string $timer = null;

    private readonly float $started;

    /** @var list<float> */
    private readonly array $buckets;

    /**
     * @param (Closure(): array<string, array<string, WorkerState>>)|null $workerStates the workers' states, as
     *                                                                                 `$supervisor->states(...)`
     * @param list<float> $buckets the request histogram's upper bounds, in seconds, rising
     *
     * @throws InvalidArgumentException when the buckets are not rising numbers above 0
     */
    public function __construct(private readonly ?Closure $workerStates = null, array $buckets = self::BUCKETS)
    {
        if ($buckets === []) {
            throw new InvalidArgumentException('a histogram has at least one bucket');
        }
        $previous = 0.0;
        foreach ($buckets as $bound) {
            if ($bound <= $previous) {
                throw new InvalidArgumentException('the buckets are rising numbers above 0');
            }
            $previous = $bound;
        }
        $this->buckets = $buckets;
        $this->lag = [array_fill(0, \count(self::LAG_BUCKETS), 0), 0.0, 0];
        $this->started = microtime(true);
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        $start = hrtime(true);
        try {
            $response = $requestHandler->handleRequest($request);
        } catch (HttpErrorException $error) {
            $this->record($request, $error->getStatus(), $start);

            throw $error;
        } catch (Throwable $error) {
            $this->record($request, HttpStatus::INTERNAL_SERVER_ERROR, $start);

            throw $error;
        }
        $this->record($request, $response->getStatus(), $start);

        return $response;
    }

    /** Starts measuring the event loop's lag (a timer that does not keep the loop running). */
    public function start(): void
    {
        if ($this->timer !== null) {
            return;
        }
        $due = hrtime(true) + (int) (self::LAG_EVERY * 1e9);
        $this->timer = EventLoop::unreference(EventLoop::repeat(self::LAG_EVERY, function () use (&$due): void {
            $now = hrtime(true);
            $this->observeLag(max(0, $now - $due) / 1e9);
            $due = $now + (int) (self::LAG_EVERY * 1e9);
        }));
    }

    public function stop(): void
    {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
    }

    /** Counts a lag of the event loop, in seconds (the timer does it; exposed for tests). */
    public function observeLag(float $seconds): void
    {
        $this->lag = self::observed($this->lag, self::LAG_BUCKETS, $seconds);
    }

    /**
     * The handler of the metrics page. With a token, a request must bear it (`Authorization: Bearer ...`); without,
     * only a request from this machine is answered.
     *
     * @return Closure(Request): Response
     */
    public function endpoint(?string $token = null): Closure
    {
        return function (Request $request) use ($token): Response {
            if ($token !== null && $token !== '') {
                $sent = $request->getHeader('authorization') ?? '';
                if (!hash_equals('Bearer ' . $token, $sent)) {
                    return new Response(HttpStatus::UNAUTHORIZED, ['content-type' => 'text/plain; charset=utf-8', 'www-authenticate' => 'Bearer'], "The metrics need a token\n");
                }
            } else {
                $address = $request->getClient()->getRemoteAddress();
                $ip = $address instanceof InternetAddress ? $address->getAddress() : '';
                if ($ip !== '::1' && !str_starts_with($ip, '127.')) {
                    return new Response(HttpStatus::FORBIDDEN, ['content-type' => 'text/plain; charset=utf-8'], "The metrics are for this machine only: set METRICS_TOKEN to read them from elsewhere\n");
                }
            }

            return new Response(HttpStatus::OK, ['content-type' => 'text/plain; version=0.0.4; charset=utf-8', 'cache-control' => 'no-store'], $this->text());
        };
    }

    /** The metrics in Prometheus' text format (0.0.4). */
    public function text(): string
    {
        $out = "# HELP http_requests_total Requests answered, by method, route and status.\n# TYPE http_requests_total counter\n";
        foreach ($this->requests as [$method, $route, $status, $count]) {
            $out .= 'http_requests_total' . self::labels(['method' => $method, 'route' => $route, 'status' => $status]) . " {$count}\n";
        }
        $out .= "# HELP http_request_duration_seconds Time to the answer's head, by method and route.\n# TYPE http_request_duration_seconds histogram\n";
        foreach ($this->durations as $key => [$counts, $sum, $count]) {
            [$method, $route] = $this->routes[$key];
            $out .= self::histogram('http_request_duration_seconds', ['method' => $method, 'route' => $route], $this->buckets, $counts, $sum, $count);
        }
        if ($this->workerStates !== null) {
            $out .= "# HELP raphp_workers The workers' processes, by pool and state.\n# TYPE raphp_workers gauge\n";
            foreach (($this->workerStates)() as $pool => $members) {
                $byState = array_fill_keys(array_map(static fn(WorkerState $state): string => $state->value, WorkerState::cases()), 0);
                foreach ($members as $state) {
                    ++$byState[$state->value];
                }
                foreach ($byState as $state => $count) {
                    $out .= 'raphp_workers' . self::labels(['pool' => $pool, 'state' => $state]) . " {$count}\n";
                }
            }
        }
        $out .= "# HELP raphp_event_loop_lag_seconds How late a timer fires: time nothing else could run.\n# TYPE raphp_event_loop_lag_seconds histogram\n";
        $out .= self::histogram('raphp_event_loop_lag_seconds', [], self::LAG_BUCKETS, ...$this->lag);
        $out .= "# HELP raphp_php_memory_bytes Memory PHP has taken from the system.\n# TYPE raphp_php_memory_bytes gauge\n";
        $out .= 'raphp_php_memory_bytes ' . memory_get_usage(true) . "\n";
        $out .= "# HELP process_start_time_seconds When the process started, in seconds since the epoch.\n# TYPE process_start_time_seconds gauge\n";

        return $out . 'process_start_time_seconds ' . self::number($this->started) . "\n";
    }

    private function record(Request $request, int $status, int $start): void
    {
        $seconds = (hrtime(true) - $start) / 1e9;
        $method = \in_array($request->getMethod(), self::METHODS, true) ? $request->getMethod() : 'OTHER';
        $route = $request->hasAttribute(Router::ROUTE) ? $request->getAttribute(Router::ROUTE) : null;
        $route = \is_string($route) ? $route : '(unmatched)';
        $key = "{$method} {$route} {$status}";
        $this->requests[$key] ??= [$method, $route, (string) $status, 0];
        ++$this->requests[$key][3];
        $key = "{$method} {$route}";
        $this->routes[$key] = [$method, $route];
        $this->durations[$key] = self::observed($this->durations[$key] ?? [array_fill(0, \count($this->buckets), 0), 0.0, 0], $this->buckets, $seconds);
    }

    /**
     * @param array{list<int>, float, int} $histogram
     * @param list<float> $bounds
     *
     * @return array{list<int>, float, int} the histogram with `$value` counted
     */
    private static function observed(array $histogram, array $bounds, float $value): array
    {
        [$counts, $sum, $count] = $histogram;
        $counts = array_map(static fn(int $n, float $bound): int => $value <= $bound ? $n + 1 : $n, $counts, $bounds);

        return [$counts, $sum + $value, $count + 1];
    }

    /**
     * @param array<string, string> $labels
     * @param list<float> $bounds
     * @param list<int> $counts cumulative already: each bucket counts every value up to its bound
     */
    private static function histogram(string $name, array $labels, array $bounds, array $counts, float $sum, int $count): string
    {
        $out = '';
        foreach ($bounds as $i => $bound) {
            $out .= "{$name}_bucket" . self::labels([...$labels, 'le' => self::number($bound)]) . " {$counts[$i]}\n";
        }
        $out .= "{$name}_bucket" . self::labels([...$labels, 'le' => '+Inf']) . " {$count}\n";
        $out .= "{$name}_sum" . self::labels($labels) . ' ' . self::number($sum) . "\n";

        return $out . "{$name}_count" . self::labels($labels) . " {$count}\n";
    }

    /** @param array<string, string> $labels */
    private static function labels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }
        $parts = [];
        foreach ($labels as $name => $value) {
            $parts[] = $name . '="' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value) . '"';
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(\sprintf('%.6F', $value), '0'), '.'); // 0.5, 60, 0.001; never empty: 0.000000 is 0
    }
}
