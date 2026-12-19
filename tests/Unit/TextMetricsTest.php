<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Cards\Fonts;
use Jtargosz\Wrapped\Cards\Svg;
use Jtargosz\Wrapped\Cards\TextMetrics;
use PHPUnit\Framework\TestCase;

final class TextMetricsTest extends TestCase
{
    public function test_width_adds_up_the_measured_advances(): void
    {
        $metrics = TextMetrics::inter();

        $this->assertSame(0.0, $metrics->width('', 100));
        $this->assertEqualsWithDelta(3 * $metrics->width('M', 100), $metrics->width('MMM', 100), 0.001);
        $this->assertGreaterThan($metrics->width('Laravel', 100, 400), $metrics->width('Laravel', 100, 900));
        $this->assertEqualsWithDelta($metrics->width('ab', 50) + 4, $metrics->width('ab', 50, 400, 4), 0.001);
        // Characters Inter's files do not have count as wide, so text never overflows.
        $this->assertSame(100.0, $metrics->width('🚀', 100));
    }

    public function test_wrap_keeps_every_line_inside_the_width(): void
    {
        $metrics = TextMetrics::inter();
        $text = 'The first commit was made on 2 Apr 2019, 7 years ago.';
        $lines = $metrics->wrap($text, 48, 500);

        $this->assertGreaterThan(1, count($lines));
        $this->assertSame($text, implode(' ', $lines));

        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(500 * TextMetrics::SAFETY, $metrics->width($line, 48));
        }
    }

    public function test_long_paths_break_after_a_slash(): void
    {
        $lines = TextMetrics::inter()->wrap('app/Http/Controllers/CheckoutController.php changed in 48 commits.', 48, 600);

        $this->assertStringEndsWith('/', $lines[0]);
        $this->assertStringStartsWith('app/', $lines[0]);
    }

    public function test_too_many_lines_end_with_an_ellipsis(): void
    {
        $lines = TextMetrics::inter()->wrap(str_repeat('word ', 40), 40, 400, 400, 2);

        $this->assertCount(2, $lines);
        $this->assertStringEndsWith('…', $lines[1]);
        $this->assertLessThanOrEqual(400 * TextMetrics::SAFETY, TextMetrics::inter()->width($lines[1], 40));
    }

    public function test_fit_shrinks_text_to_the_width(): void
    {
        $metrics = TextMetrics::inter();

        $this->assertSame(300.0, $metrics->fit('220', 888, 300, 100, 900));

        $size = $metrics->fit('13.46.0', 888, 300, 100, 900);
        $this->assertLessThan(300, $size);
        $this->assertGreaterThan(100, $size);
        $this->assertLessThanOrEqual(888 * TextMetrics::SAFETY, $metrics->width('13.46.0', $size, 900));
        // Never below the smallest size; the caller shortens the text then.
        $this->assertSame(100.0, $metrics->fit(str_repeat('9', 200), 888, 300, 100, 900));
    }

    public function test_fonts_add_latin_extended_only_when_the_text_needs_it(): void
    {
        $fonts = new Fonts;

        $this->assertSame(['latin'], $fonts->subsetsFor('Acme Shop · 2026 – “quoted” … ı'));
        $this->assertSame(['latin', 'latin-ext'], $fonts->subsetsFor('Sklep Łódź'));
        $this->assertSame(['latin', 'latin-ext'], $fonts->subsetsFor('Dvořák'));
    }

    public function test_svg_text_is_escaped_and_cleaned(): void
    {
        $this->assertSame('&lt;b&gt; &amp; &quot;x&quot; &apos;y&apos;', Svg::escape("<b> & \"x\" 'y'"));
        $this->assertSame('ab', Svg::clean("a\x01\x1F\u{FFFE}b"));
        $this->assertSame("a\tb\nc", Svg::clean("a\tb\nc"));
        $this->assertSame('12.5', Svg::number(12.5));
        $this->assertSame('0', Svg::number(-0.001));
    }
}
