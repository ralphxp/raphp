<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use PHPUnit\Framework\TestCase;
use Raphp\Http\HttpStatus;

/** The status codes by name (plan P10.11): Amp's names, each with its reason phrase. */
final class HttpStatusTest extends TestCase
{
    public function testEveryNamedCodeHasItsReasonPhrase(): void
    {
        $constants = (new \ReflectionClass(HttpStatus::class))->getConstants();
        self::assertCount(62, $constants);
        foreach ($constants as $name => $code) {
            self::assertIsInt($code);
            self::assertNotSame('', HttpStatus::getReason($code), $name);
        }
        self::assertSame(['Not Found', 'Content Too Large', 'Unprocessable Content', ''], [HttpStatus::getReason(HttpStatus::NOT_FOUND), HttpStatus::getReason(HttpStatus::PAYLOAD_TOO_LARGE), HttpStatus::getReason(422), HttpStatus::getReason(299)]);
        self::assertSame(HttpStatus::CONTENT_TOO_LARGE, HttpStatus::PAYLOAD_TOO_LARGE);
    }
}
