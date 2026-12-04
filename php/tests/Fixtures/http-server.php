<?php

/**
 * A Raphp HTTP server under the real kernel, for the Ctrl-C test of plan P7.2. It serves /slow (0.5 s), asks itself
 * for /slow, prints "HANDLING" when the handler has started (the test then sends SIGINT), and prints "ANSWERED <status>"
 * when its own request has been answered. The kernel's exit code is the process's.
 */

declare(strict_types=1);

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as ClientRequest;

use function Raphp\Async\async;

use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Core\Kernel;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\NullHandler;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Response;

require __DIR__ . '/../../../vendor/autoload.php';

$logger = new Logger('fixture', [new NullHandler()]);
$kernel = new Kernel($logger, 5.0);
$server = new HttpServer($logger);
$server->route('GET', '/slow', static function (): Response {
    fwrite(STDOUT, "HANDLING\n");
    delay(0.5);

    return new Response(body: 'slow done');
});
$server->expose('127.0.0.1:0');
// Registered before the server's hook, so it runs after it (hooks run last-registered first): once the server has
// stopped, the fixture's own client reads its answer before the process ends.
/** @var DeferredFuture<string> $answered */
$answered = new DeferredFuture();
// It also reports whether the server's hook closed the listener: a new connection must be refused.
$kernel->onShutdown(static function () use ($answered): void {
    $address = $answered->getFuture()->await();
    // One plain attempt: SocketNetwork's connect retries a refusal for about 6 s (F78), past the shutdown budget.
    $probe = @stream_socket_client("tcp://{$address}", $code, $message, 1.0);
    fwrite(STDOUT, $probe === false ? "LISTENER CLOSED\n" : "LISTENER OPEN\n");
}, 'fixture client');
$server->attach($kernel);

exit($kernel->run(static function (Kernel $kernel) use ($server, $answered): void {
    $server->start();
    $address = $server->addresses()[0];
    async(static function () use ($address, $answered): void {
        $response = HttpClientBuilder::buildDefault()->request(new ClientRequest("http://{$address}/slow"));
        $body = $response->getBody()->buffer();
        fwrite(STDOUT, "ANSWERED {$response->getStatus()} {$body}\n");
        $answered->complete($address);
    });
    $kernel->awaitStop();
}));
