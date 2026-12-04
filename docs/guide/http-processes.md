# Several HTTP processes on one port

One PHP process uses one CPU. To serve with every core, run several HTTP processes on the same port (plan P10.5).
The master starts them like workers, replaces one that crashes, and reloads them without dropping a request.

```php
use Raphp\Http\HttpProcess;
use Raphp\Http\HttpProcesses;
use Raphp\Http\HttpServer;
use Raphp\Http\MasterCalls;
use Raphp\Worker\WorkerArguments;

if (HttpProcess::isOne()) {
    // This program, started again by the master as an HTTP process: the same routes as ever.
    $master = new ArrayObject();
    $server = new HttpServer($logger);
    $server->route('GET', '/primes', static function () use ($master): Response {
        return new Response(body: json_encode($master['calls']->call('primes', 'count', ['below' => 1000])));
    });
    exit(HttpProcess::run($server, WorkerArguments::parse($argv), $logger, static function (MasterCalls $calls) use ($master): void {
        $master['calls'] = $calls;   // calls to the master's compute pools, relayed by the master
    }));
}

// The master: the compute pools as before, and the HTTP processes.
$processes = new HttpProcesses($spawner, $logger, (new SelfCommand())->resolve(__FILE__), 'tcp://0.0.0.0:8080', processes: 4, workers: $supervisor);
$processes->start();     // returns once every process listens
$processes->reload();    // new processes first; the old ones finish their requests, then end
$processes->stop();
```

## How the port is shared

- **Linux:** each process listens with `SO_REUSEPORT`, and the kernel spreads the connections between them.
- **macOS and the BSDs:** the master listens once and every process accepts from that listener, inherited on
  descriptor 4 (`SO_REUSEPORT` exists there but does not spread the load). Pass `reusePort: false` to use this way on
  Linux too.
- **Windows:** not yet; one process serves. PHP cannot hand a socket to a child there, and the way is decided with
  numbers on a Windows machine.

## What is shared, and what is not

The compute pools stay the master's: a call from an HTTP process (`MasterCalls::call()`) is relayed by the master, so
there is one set of workers, one restart policy, and one place to see them (D96). The relay costs a hop: one call at
a time took 150 to 440 µs more than from the master on the development machine.

Each HTTP process has its own memory. So these are **per process**:

- **in-memory sessions** (`MemorySessionStorage`): a visitor's next request may reach another process. Use a storage
  that every process reads, or one process.
- **WebSocket connections**: a `Broadcaster` reaches the connections of its own process.
- counters, caches, anything kept in a variable.

## Measured

On a 4-core laptop (oha on the same machine, 50 connections), a small JSON answer: 8,589 requests/s with one process,
12,410 with two, 18,271 with four (`SO_REUSEPORT`); 6,551, 15,009 and 18,298 with the inherited listener. The cores
are shared with the load tool, which is the limit at four. `php tools/bench/http-scale.php` measures it again.
