<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui;

use PHPUnit\Framework\TestCase;
use Raphp\Ui\Widget\InvalidWidgetException;
use Raphp\Ui\Window;

/** How a window opens (plan P4.5): its defaults and the limits it refuses when made. */
final class WindowTest extends TestCase
{
    public function testDefaultsAndLimitsAccepted(): void
    {
        $default = new Window();
        self::assertSame(['', 800.0, 600.0], [$default->title, $default->width, $default->height]);

        $edges = new Window(title: str_repeat('t', 1_024), width: 1, height: 100_000);
        self::assertSame(100_000.0, $edges->height);
    }

    public function testValuesTheShimWouldRefuseAreRefused(): void
    {
        $cases = [
            'Window: title is longer than 1024 bytes' => static fn(): Window => new Window(title: str_repeat('t', 1_025)),
            'Window: title is not valid UTF-8' => static fn(): Window => new Window(title: "caf\xC3"),
            'Window: width must be a number from 1 to 100000' => static fn(): Window => new Window(width: 0.5),
            'Window: height must be a number from 1 to 100000' => static fn(): Window => new Window(height: 100_001),
        ];
        foreach ($cases as $message => $make) {
            try {
                $make();
                self::fail("expected: {$message}");
            } catch (InvalidWidgetException $refusal) {
                self::assertSame($message, $refusal->getMessage());
            }
        }
        $this->expectException(InvalidWidgetException::class);
        new Window(width: NAN);
    }
}
