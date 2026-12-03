<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Theme;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Theme\ColorScheme;
use Raphp\Ui\Theme\Spacing;
use Raphp\Ui\Theme\Theme;
use Raphp\Ui\Widget\InvalidWidgetException;

/**
 * Themes (plan P4.7): the light and dark tokens, the refusals, and the `app.theme` command the real shim takes.
 */
final class ThemeTest extends TestCase
{
    public function testTheDefaultIsTheLightLookTheShimDrawsWithoutATheme(): void
    {
        $light = new Theme();

        self::assertSame(ColorScheme::Light, $light->scheme);
        self::assertSame(['op' => 'app.theme', 'colors' => [
            'background' => '#FFFFFF', 'text' => '#202020', 'text_disabled' => '#9A9A9A', 'placeholder' => '#8A8A8A',
            'button' => '#E6E6E6', 'button_hover' => '#D8D8D8', 'button_pressed' => '#C4C4C4', 'border' => '#B4B4B4',
            'border_hover' => '#808080', 'accent' => '#2D6CDF', 'track' => '#DCDCDC',
        ], 'font_family' => null], $light->toCommand(), 'the same values as the shim\'s own default (theme.rs)');
    }

    public function testTheDarkPresetAndNamedChanges(): void
    {
        $dark = Theme::dark(accent: '#E5534B', fontFamily: 'Inter');
        $light = new Theme(accent: '#C0392B', spacing: new Spacing(small: 6));

        self::assertSame(ColorScheme::Dark, $dark->scheme);
        self::assertSame('#1E1E1E', $dark->background);
        self::assertSame('#E5534B', $dark->toCommand()['colors']['accent']);
        self::assertSame('Inter', $dark->toCommand()['font_family']);
        self::assertSame('#C0392B', $light->accent);
        self::assertSame(6.0, $light->spacing->small);
        self::assertSame(16.0, $light->spacing->large);
    }

    /**
     * @return iterable<string, array{Closure(): mixed, non-empty-string}>
     */
    public static function refused(): iterable
    {
        yield 'a named color' => [static fn(): Theme => new Theme(accent: 'red'), 'Theme: accent must be "#RRGGBB" or "#RRGGBBAA"'];
        yield 'too short' => [static fn(): Theme => new Theme(background: '#FFF'), 'Theme: background must be'];
        yield 'not hex' => [static fn(): Theme => Theme::dark(text: '#GG0000'), 'Theme: text must be'];
        yield 'trailing newline' => [static fn(): Theme => new Theme(track: "#FFFFFF\n"), 'Theme: track must be'];
        yield 'empty family' => [static fn(): Theme => new Theme(fontFamily: ' '), 'Theme: fontFamily must be a family name'];
        yield 'control in family' => [static fn(): Theme => new Theme(fontFamily: "A\tB"), 'Theme: fontFamily must be a family name'];
        yield 'family too long' => [static fn(): Theme => new Theme(fontFamily: str_repeat('f', 257)), 'Theme: fontFamily is longer than 256 bytes'];
        yield 'spacing below 0' => [static fn(): Spacing => new Spacing(small: -1), 'Spacing: small must be a number from 0 to 10000'];
        yield 'spacing too big' => [static fn(): Spacing => new Spacing(xlarge: 10_001), 'Spacing: xlarge must be a number from 0 to 10000'];
    }

    /**
     * @param Closure(): mixed $make
     * @param non-empty-string $message
     */
    #[DataProvider('refused')]
    public function testAValueTheShimWouldRefuseIsRefusedWhenMade(Closure $make, string $message): void
    {
        try {
            $make();
            self::fail("expected: {$message}");
        } catch (InvalidWidgetException $refusal) {
            self::assertStringStartsWith($message, $refusal->getMessage());
        }
    }

    public function testTheShimTakesBothPresetsAndTheDarkOneChangesWhatIsDrawn(): void
    {
        $shim = ShimFixture::library()->start();
        try {
            $shim->send([['op' => 'window.create', 'id' => 1, 'width' => 40, 'height' => 30]]);
            $shim->advance(20);
            $before = substr($shim->frame(1)->pixels, 0, 4);

            $shim->send([Theme::dark()->toCommand()]);
            $shim->advance(20);
            $dark = substr($shim->frame(1)->pixels, 0, 4);

            $shim->send([(new Theme(fontFamily: 'Some Family'))->toCommand()]);
            $shim->advance(20);
            $light = substr($shim->frame(1)->pixels, 0, 4);
            $events = $shim->drain();
        } finally {
            $shim->close();
        }

        $errors = array_filter($events, static fn(ShimEvent $event): bool => $event->type === 'error');
        self::assertSame([], array_map(static fn(ShimEvent $event): array => $event->fields, array_values($errors)));
        self::assertSame("\xFF\xFF\xFF\xFF", $before, 'white, the default');
        self::assertSame("\x1E\x1E\x1E\xFF", $dark, 'the dark background');
        self::assertSame("\xFF\xFF\xFF\xFF", $light, 'back to light (the family is ignored headless)');
    }
}
