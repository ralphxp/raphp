<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http1;

use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\Command;

/** A short run of the HTTP/1.1 parser's fuzzer (`tools/fuzz/http1.php`, plan P10.4b), with a fixed seed. */
final class FuzzTest extends TestCase
{
    public function testTheParserSurvivesMutatedRequests(): void
    {
        [$code, $out, $err] = Command::run([PHP_BINARY, __DIR__ . '/../../../../../tools/fuzz/http1.php', '--runs=3000', '--seed=10']);

        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('3000 inputs, seed 10', $out);
        self::assertStringContainsString('no failure', $out);
    }
}
