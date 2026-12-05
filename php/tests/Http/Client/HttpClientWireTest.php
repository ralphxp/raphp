<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Client;

use Closure;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;

use function Raphp\Async\delay;

use Raphp\Async\NullCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Client\Internal\ConnectionPool;
use Raphp\Http\Client\Request;
use Raphp\Http\ClientLimits;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpClientException;
use Raphp\Http\Uri;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Stream\StreamException;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * The HTTP/1.1 client's own wire handling (plan P10.9), against a server that answers with scripted bytes: framing,
 * interim answers, limits on the head and the body, keep-alive, and what happens to a connection that is dropped.
 */
final class HttpClientWireTest extends AsyncTestCase
{
    private ?ServerSocket $raw = null;

    /** @var list<string> each request's head, as it arrived */
    private array $heads = [];

    private int $accepted = 0;

    /** @var list<int> numbers of the connections the client closed */
    private array $ended = [];

    protected function tearDown(): void
    {
        $this->raw?->close();
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testABodyIsReadByLengthInChunksOrToTheEnd(): void
    {
        $url = $this->serve(static function (Socket $socket, string $head): void {
            if (str_contains($head, '/chunked')) {
                $socket->write("HTTP/1.1 200 OK\r\ntransfer-encoding: chunked\r\n\r\n5\r\nhello\r\n1;x=y\r\n!\r\n0\r\nx-trailer: 1\r\n\r\n");
            } elseif (str_contains($head, '/last')) {
                $socket->write("HTTP/1.1 200 OK\r\nconnection: Keep-Alive, close\r\ncontent-length: 4\r\n\r\nlast");
            } elseif (str_contains($head, '/close')) {
                $socket->write("HTTP/1.1 200 OK\r\nconnection: close\r\n\r\nuntil the end");
                $socket->end();
            } else {
                $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 2\r\n\r\nok");
            }
        });
        $client = new HttpClient(new ClientLimits(inactivityTimeout: 1.0));

        self::assertSame('hello!', $client->request(new Request("{$url}/chunked"))->getBody()->buffer());
        self::assertSame('ok', $client->request(new Request("{$url}/length"))->getBody()->buffer());
        self::assertSame(1, $this->accepted, 'chunked and length answers keep the connection');
        self::assertSame('until the end', $client->request(new Request("{$url}/close"))->getBody()->buffer());
        self::assertSame('ok', $client->request(new Request("{$url}/length"))->getBody()->buffer());
        self::assertSame(2, $this->accepted, 'a body to the end of the connection is not kept');
        self::assertSame('last', $client->request(new Request("{$url}/last"))->getBody()->buffer());
        self::assertSame('ok', $client->request(new Request("{$url}/length"))->getBody()->buffer());
        self::assertSame(3, $this->accepted, '`connection: close` is not kept, even with a length');
    }

    public function testAHeadAnswerHasNoBodyWhateverItsLengthSays(): void
    {
        $url = $this->serve(static function (Socket $socket, string $head): void {
            $socket->write(str_starts_with($head, 'HEAD') ? "HTTP/1.1 200 OK\r\ncontent-length: 10\r\n\r\n" : "HTTP/1.1 200 OK\r\ncontent-length: 2\r\n\r\nok");
        });
        $client = new HttpClient(new ClientLimits(inactivityTimeout: 0.5));

        $response = $client->request(new Request($url, 'HEAD'));
        self::assertSame(['10'], $response->getHeaderArray('content-length'));
        self::assertSame('', $response->getBody()->buffer());
        self::assertSame('ok', $client->request(new Request($url))->getBody()->buffer());
        self::assertSame(1, $this->accepted);
    }

    public function testInterimAnswersAreSkippedAndASwitchIsRefused(): void
    {
        $url = $this->serve(static function (Socket $socket, string $head): void {
            $socket->write(str_contains($head, '/upgrade')
                ? "HTTP/1.1 101 Switching Protocols\r\nupgrade: x\r\n\r\n"
                : "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 103 Early Hints\r\nlink: </a>\r\n\r\nHTTP/1.1 201 Created\r\ncontent-length: 0\r\n\r\n");
        });
        $client = new HttpClient();

        self::assertSame(201, $client->request(new Request($url))->getStatus());
        self::assertSame('switched protocols', $this->failure(static fn() => $client->request(new Request("{$url}/upgrade")), 'switched protocols'));
    }

    public function testAnUnclearLengthAndAnOversizedHeadAreRefused(): void
    {
        $url = $this->serve(static function (Socket $socket, string $head): void {
            if (str_contains($head, '/endless')) {
                $socket->write("HTTP/1.1 200 OK\r\n" . str_repeat("x-filler: 0123456789\r\n", 200)); // never ends
                delay(5);

                return;
            }
            $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 2, 3\r\n\r\nok");
        });
        $client = new HttpClient(new ClientLimits(headerBytes: 1024, inactivityTimeout: 2.0));

        self::assertSame('content-length', $this->failure(static fn() => $client->request(new Request($url)), 'content-length'));
        self::assertSame('over 1024 bytes', $this->failure(static fn() => $client->request(new Request("{$url}/endless")), 'over 1024 bytes'));
    }

    public function testADeclaredLengthOverTheLimitFailsBeforeAnyOfItIsRead(): void
    {
        $url = $this->serve(static function (Socket $socket): void {
            $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 5000\r\n\r\n0123456789"); // and then nothing
            delay(5);
        });
        $response = (new HttpClient(new ClientLimits(responseBytes: 1000, inactivityTimeout: 3.0)))->request(new Request($url));

        try {
            $response->getBody()->buffer();
            self::fail('a body over the limit was read');
        } catch (StreamException $error) {
            self::assertStringContainsString('(content-length 5000)', $error->getMessage());
        }
    }

    public function testAStreamBodyIsSentInChunks(): void
    {
        $received = '';
        $url = $this->serve(static function (Socket $socket, string $head, string $rest) use (&$received): void {
            while (!str_contains($rest, "0\r\n\r\n") && ($chunk = $socket->read()) !== null) {
                $rest .= $chunk;
            }
            $received = $rest;
            $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 0\r\n\r\n");
        });

        (new HttpClient())->request(new Request($url, 'POST', new ReadableIterableStream(['abc', '', 'de'])));
        self::assertStringContainsString("\r\ntransfer-encoding: chunked", $this->heads[0]);
        self::assertStringNotContainsString('content-length', $this->heads[0]);
        self::assertSame("3\r\nabc\r\n2\r\nde\r\n0\r\n\r\n", $received);
    }

    public function testCancellingAWriteTheServerDoesNotReadClosesTheConnection(): void
    {
        $url = $this->serve(static function (): void {
            delay(5); // reads nothing
        });

        $started = hrtime(true);
        try {
            (new HttpClient())->request(new Request($url, 'POST', str_repeat('x', 64 * 1024 * 1024)), new TimeoutCancellation(0.2));
            self::fail('the request was answered');
        } catch (CancelledException) {
        }
        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
    }

    public function testAReadOfABodyThatStallsCanBeCancelled(): void
    {
        $url = $this->serve(static function (Socket $socket): void {
            $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 100\r\n\r\n" . str_repeat('x', 10));
            delay(5);
        });
        $response = (new HttpClient())->request(new Request($url));
        self::assertSame(str_repeat('x', 10), $response->getBody()->read());

        $started = hrtime(true);
        try {
            $response->getBody()->read(new TimeoutCancellation(0.1));
            self::fail('the read should be cancelled');
        } catch (CancelledException) {
        }
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'cancelled, not waiting for the server');
    }

    public function testABodyDroppedBeforeItsEndClosesItsConnection(): void
    {
        $url = $this->serve(static function (Socket $socket): void {
            $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 100000\r\n\r\n" . str_repeat('x', 1000));
        });
        $client = new HttpClient();

        $response = $client->request(new Request($url));
        self::assertNotNull($response->getBody()->read());
        unset($response);
        delay(0.1);
        self::assertSame([1], $this->ended, 'the rest of that body would be in the way of the next answer');
    }

    public function testARedirectToAnotherSchemeIsHandedBack(): void
    {
        $url = $this->serve(static function (Socket $socket): void {
            $socket->write("HTTP/1.1 302 Found\r\nlocation: ftp://files.example/\r\ncontent-length: 0\r\n\r\n");
        });

        $response = (new HttpClient())->request(new Request($url));
        self::assertSame([302, 'ftp://files.example/'], [$response->getStatus(), $response->getHeader('location')]);
    }

    public function testAFailedConnectionDoesNotTakeAPlace(): void
    {
        $client = new HttpClient(new ClientLimits(connectionsPerHost: 1, connectTimeout: 1.0));

        for ($i = 0; $i < 2; ++$i) {
            try {
                $client->request(new Request('http://127.0.0.1:1/'), new TimeoutCancellation(2.0));
                self::fail('a closed port answered');
            } catch (HttpClientException $error) {
                self::assertStringContainsString('cannot connect', $error->getMessage(), "attempt {$i}");
            }
        }
    }

    public function testAnIdleConnectionIsClosedAfterAWhile(): void
    {
        $url = $this->serve(static function (Socket $socket): void {
            $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 2\r\n\r\nok");
        });
        $pool = new ConnectionPool(1, new SocketNetwork(), Tls::client(), idleSeconds: 0.05);

        $connection = $pool->acquire(Uri::parse($url), new ClientLimits(), new NullCancellation());
        self::assertSame('ok', $connection->send(new Request($url), new ClientLimits(), new NullCancellation())->getBody()->buffer());
        self::assertSame([], $this->ended, 'kept');
        delay(0.2);
        self::assertSame([1], $this->ended);
    }

    /**
     * A server that reads each request's head and lets `$answer` write the answer; keeps the connection for more.
     *
     * @param Closure(Socket, string, string): void $answer gets the socket, the head and what came after it
     */
    private function serve(Closure $answer): string
    {
        $this->raw = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $raw = $this->raw;
        async(function () use ($raw, $answer): void {
            while ($socket = $raw->accept()) {
                $number = ++$this->accepted;
                async(function () use ($socket, $answer, $number): void {
                    $buffer = '';
                    while (true) {
                        while (!str_contains($buffer, "\r\n\r\n")) {
                            $chunk = $socket->read();
                            if ($chunk === null) {
                                $this->ended[] = $number;
                                $socket->close();

                                return;
                            }
                            $buffer .= $chunk;
                        }
                        [$head, $buffer] = explode("\r\n\r\n", $buffer, 2);
                        $this->heads[] = $head;
                        $answer($socket, $head, $buffer);
                        $buffer = '';
                        if ($socket->isClosed()) {
                            $this->ended[] = $number;

                            return;
                        }
                    }
                });
            }
        });

        return 'http://' . $raw->getAddress()->toString();
    }

    /**
     * The part of the failure's message (or its previous exception's) that was expected, or the whole message.
     *
     * @param Closure(): mixed $request
     */
    private function failure(Closure $request, string $expected): string
    {
        try {
            $request();
        } catch (HttpClientException|StreamException $error) {
            $message = $error->getMessage() . ' / ' . $error->getPrevious()?->getMessage();

            return str_contains($message, $expected) ? $expected : $message;
        }
        self::fail('it was answered');
    }
}
