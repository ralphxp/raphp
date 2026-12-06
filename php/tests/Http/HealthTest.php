<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use PHPUnit\Framework\TestCase;
use Raphp\Http\Health;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Supervisor\WorkerState;
use Raphp\Tests\Support\TestClient;

/** Health checks (plan P11.7): live while answering; ready once every pool has a member ready. */
final class HealthTest extends TestCase
{
    public function testLive(): void
    {
        self::assertSame([200, '{"status":"live"}'], self::parts((new Health())->live(self::request())));
    }

    public function testReadyOnceEveryPoolHasAMemberReady(): void
    {
        $states = ['db' => ['db-1' => WorkerState::Starting, 'db-2' => WorkerState::Handshaking], 'images' => ['images-1' => WorkerState::Ready]];
        $health = new Health(static function () use (&$states): array {
            return $states;
        });

        self::assertSame([503, '{"status":"not ready","workers":{"db":{"ready":0,"members":2},"images":{"ready":1,"members":1}}}'], self::parts($health->ready(self::request())));
        $states['db']['db-2'] = WorkerState::Ready;
        self::assertSame([200, '{"status":"ready","workers":{"db":{"ready":1,"members":2},"images":{"ready":1,"members":1}}}'], self::parts($health->ready(self::request())));
        $states['images']['images-1'] = WorkerState::Crashed;
        self::assertSame(503, $health->ready(self::request())->getStatus(), 'a pool with none ready: not ready');
    }

    public function testReadyWithoutWorkers(): void
    {
        $answer = (new Health())->ready(self::request());
        self::assertSame([200, '{"status":"ready","workers":{}}'], self::parts($answer));
        self::assertSame('application/json', $answer->getHeader('content-type'));
        self::assertSame('no-store', $answer->getHeader('cache-control'));
        self::assertSame([200, '{"status":"ready","workers":{}}'], self::parts((new Health(static fn(): array => []))->ready(self::request())));
    }

    private static function request(): Request
    {
        return new Request(TestClient::make(), 'GET', Uri::parse('http://example.org/health'));
    }

    /** @return array{int, string} */
    private static function parts(Response $response): array
    {
        return [$response->getStatus(), rtrim($response->getBody()->read() ?? '', "\n")];
    }
}
