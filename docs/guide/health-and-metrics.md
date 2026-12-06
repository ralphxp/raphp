# Health and Metrics

An application made from the template answers two health checks and a metrics page for Prometheus. They are off
unless `bootstrap/app.php` turns them on; the template does:

```php
return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    ->withHealth()     // GET /health, GET /health/ready
    ->withMetrics()    // GET /metrics
    ->create();
```

Either takes another path: `->withHealth('/_health')`, `->withMetrics('/_metrics')`. A route of yours on the same
path stops the start.

## Health

For a load balancer or an orchestrator:

| Path | Answers | Use it as |
|---|---|---|
| `GET /health` | `200 {"status":"live"}` while the server answers at all | a liveness check: when it fails, restart the program |
| `GET /health/ready` | `200` once every pool of workers has a member ready, `503` until then | a readiness check: send traffic only when it passes |

The readiness answer says how many members of each pool are ready:

```json
{"status":"ready","workers":{"db":{"ready":2,"members":2}}}
```

One ready member in each pool is enough, so a worker that crashes and restarts does not take the whole application
out of service. A pool with none ready makes it `503` again, until the supervisor has restarted one.

In Kubernetes:

```yaml
livenessProbe:  { httpGet: { path: /health,       port: 8080 } }
readinessProbe: { httpGet: { path: /health/ready, port: 8080 } }
```

## Metrics

`GET /metrics` gives Prometheus' text format:

| Metric | Type | What |
|---|---|---|
| `http_requests_total{method, route, status}` | counter | requests answered |
| `http_request_duration_seconds{method, route}` | histogram | time to the answer's head |
| `raphp_workers{pool, state}` | gauge | the workers' processes in each state (`ready`, `starting`, `crashed`, ...) |
| `raphp_event_loop_lag_seconds` | histogram | how late a timer set every half second fires |
| `raphp_php_memory_bytes` | gauge | memory PHP has taken from the system |
| `process_start_time_seconds` | gauge | when the process started |

```
http_requests_total{method="GET",route="/notes/{id}",status="200"} 1027
http_requests_total{method="GET",route="(unmatched)",status="404"} 3
http_request_duration_seconds_bucket{method="GET",route="/notes/{id}",le="0.005"} 980
raphp_workers{pool="db",state="ready"} 2
```

- `route` is the pattern that matched, never the path itself: `/notes/{id}` for `/notes/1` and `/notes/2`. A path
  that matched no route is `(unmatched)`. An unusual method is `OTHER`. The number of series therefore stays the
  number of your routes, whatever the clients send.
- The event loop's lag is the time during which the server could not answer anything, because some code held the
  loop: a slow `foreach`, a blocking call. A server that does its slow work in workers keeps it near 0. Watch its
  higher buckets.
- The duration ends when the answer's head is ready. A streamed body takes longer to send.

### Who may read them

By default only a request from this machine (`127.0.0.1` or `::1`) is answered; others get `403`. To let Prometheus
read them from elsewhere, give a token in `.env`:

```sh
METRICS_TOKEN=a-long-random-string
```

Then every request must send it, from this machine too:

```yaml
scrape_configs:
  - job_name: shop
    authorization: { credentials: a-long-random-string }
    static_configs: [{ targets: ['shop.internal:8080'] }]
```

### In your own code

`Raphp\Http\Metrics` is in the container. `$metrics->text()` gives the page. A server you build yourself can use it
as a middleware (add it first, so that it sees every answer) and serve `$metrics->endpoint($token)`:

```php
$metrics = new Metrics($supervisor->states(...));
$server->addMiddleware($metrics);
$server->route('GET', '/metrics', $metrics->endpoint());
$metrics->start();   // the event loop's lag
```

## Limits

- The counts are the process's own. With [several HTTP processes](http-processes.md), each counts its own requests,
  and Prometheus sees whichever one answered. A restart starts the counts again from zero, which Prometheus'
  `rate()` handles.
- The health and metrics paths go through your middleware like any route. A [rate limit](rate-limits.md) should not
  count them: return `null` from its key for those paths.
