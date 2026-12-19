<?php

namespace Jtargosz\Wrapped\Cards;

use Closure;
use Illuminate\Contracts\Translation\Translator;
use InvalidArgumentException;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Wrapped;

/**
 * Share cards: an SVG of each public slide in three sizes. SVG does not
 * wrap text, so lines are laid out here with Inter's measured widths, and
 * Inter travels inside the file, so a card looks the same in a README, in
 * a browser and as a PNG.
 *
 * Only a public story can be drawn: in the private story even the public
 * slides carry private details, such as the biggest commit's subject.
 */
final class CardRenderer
{
    private const TEXT = '#f4f4f8';

    private const MUTED = '#a9abc4';

    private const ACCENT = '#ff6b4a';

    private const GRADIENT = 'url(#w-accent)';

    private const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /** Slides for the README snippet, best first. */
    public const HIGHLIGHTS = ['intro', 'commits', 'laravel', 'badges', 'ai', 'tests', 'rhythm', 'streak', 'outro'];

    /**
     * Pixel sizes for each format: padding, font sizes, the gap between
     * blocks, the most lines of body text and the heatmap's height.
     */
    private const SIZES = [
        'story' => ['pad' => 96, 'small' => 32, 'title' => 44, 'headline' => 400, 'headline_min' => 110, 'hero' => 150, 'text' => 48, 'item' => 54, 'gap' => 48, 'lines' => 9, 'heatmap' => 560, 'cell' => 1.6],
        'square' => ['pad' => 80, 'small' => 28, 'title' => 38, 'headline' => 280, 'headline_min' => 90, 'hero' => 112, 'text' => 40, 'item' => 44, 'gap' => 34, 'lines' => 5, 'heatmap' => 300, 'cell' => 1.0],
        'og' => ['pad' => 64, 'small' => 22, 'title' => 28, 'headline' => 170, 'headline_min' => 60, 'hero' => 84, 'text' => 30, 'item' => 32, 'gap' => 22, 'lines' => 3, 'heatmap' => 236, 'cell' => 1.0],
    ];

    /**
     * @param  Closure(string, array<string, string>): string  $translate  a key under wrapped::story.cards
     * @param  bool  $branding  "Laravel Wrapped" and the package link at the bottom
     */
    public function __construct(
        private TextMetrics $metrics,
        private Fonts $fonts,
        private Closure $translate,
        private bool $branding = true,
    ) {}

    public static function make(Translator $translator, bool $branding = true): self
    {
        return new self(TextMetrics::inter(), new Fonts, static function (string $key, array $replace = []) use ($translator): string {
            $line = $translator->get('wrapped::story.cards.'.$key, $replace);

            return is_string($line) ? $line : $key;
        }, $branding);
    }

    public static function fileName(string $slide, CardFormat $format, string $extension = 'svg'): string
    {
        return $slide.'-'.$format->value.'.'.$extension;
    }

    /**
     * @throws InvalidArgumentException for a private story or slide
     */
    public function render(Story $story, Slide $slide, CardFormat $format): string
    {
        if (! $story->public || ! $slide->isPublic()) {
            throw new InvalidArgumentException('Cards show the public slides of a public story only.');
        }

        $size = self::SIZES[$format->value];
        $drawing = new Drawing;
        $x = (float) $size['pad'];
        $width = (float) ($format->width() - 2 * $size['pad']);
        $project = (string) ($story->meta['project'] ?? '');
        $period = is_array($story->meta['period'] ?? null) ? (string) ($story->meta['period']['label'] ?? '') : '';
        $top = (float) $size['pad'];
        $bottom = (float) ($format->height() - $size['pad']);

        // The intro and the outro name the project and the period themselves.
        if (! in_array($slide->layout, ['intro', 'outro'], true)) {
            $this->header($drawing, $project, $period, $x, $top + $size['small'] * 0.8, $size['small'], $width);
            $top += $size['small'] * 1.2 + $size['gap'];
        }

        if ($this->branding) {
            $bottom -= $this->footer($drawing, $x, $bottom, $size['small'], $width) + $size['gap'];
        }

        $space = $bottom - $top;
        $blocks = match ($slide->layout) {
            'intro' => $this->intro($drawing, $slide, $size, $x, $width, $space),
            'outro' => $this->outro($drawing, $slide, $size, $x, $width, $space),
            'heatmap' => $this->heatmap($drawing, $slide, $size, $x, $width, $space),
            'list' => $this->listing($drawing, $slide, $size, $x, $width, $space),
            'badges' => $this->badges($drawing, $slide, $size, $x, $width, $space),
            default => $this->bigNumber($drawing, $slide, $size, $x, $width, $space),
        };

        $this->place($blocks, $top, $bottom);

        return $this->document($drawing, $format, $this->describe($slide, $project, $period));
    }

    /**
     * A short text version of the card, for alt text and the SVG title.
     */
    public function describe(Slide $slide, string $project = '', string $period = ''): string
    {
        // The intro's title names the project; the outro's line is branding.
        if ($slide->layout === 'intro' || $slide->layout === 'outro') {
            return $slide->title;
        }

        $detail = $slide->layout === 'badges'
            ? implode(', ', array_map(static fn ($badge): string => is_array($badge) ? (string) ($badge['name'] ?? '') : '', (array) ($slide->values['badges'] ?? [])))
            : (string) ($slide->lines[0] ?? '');

        return implode(' · ', array_filter([$slide->title.($detail !== '' ? ': '.$detail : ''), $project, $period], static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param  array<string, int|float>  $size
     * @return list<Block>
     */
    private function bigNumber(Drawing $drawing, Slide $slide, array $size, float $x, float $width, float $space): array
    {
        $blocks = [$this->title($drawing, $slide->title, $size, $x, $width)];

        if ($slide->headline !== null && trim($slide->headline) !== '') {
            $blocks[] = $this->headline($drawing, $slide->headline, $size, $x, $width);
        }

        $footnote = is_string($slide->values['footnote'] ?? null) ? $slide->values['footnote'] : null;
        $text = $footnote === null ? $slide->lines : array_values(array_filter($slide->lines, static fn (string $line): bool => $line !== $footnote));
        $note = $footnote === null ? null : $this->paragraphs($drawing, [$footnote], $size['text'] * 0.6, 400, self::MUTED, $x, $width, $space, 3);
        $lines = $this->paragraphs($drawing, $text, $size['text'], 400, self::TEXT, $x, $width, $space - $this->height($blocks) - ($note === null ? 0 : $note->height + $size['gap'] * 0.5), $size['lines'], $note === null ? 0.0 : $size['gap'] * 0.5);

        return array_values(array_filter([...$blocks, $lines, $note]));
    }

    /**
     * @param  array<string, int|float>  $size
     * @return list<Block>
     */
    private function heatmap(Drawing $drawing, Slide $slide, array $size, float $x, float $width, float $space): array
    {
        $blocks = [$this->title($drawing, $slide->title, $size, $x, $width)];
        $lead = $this->paragraphs($drawing, array_slice($slide->lines, 0, 1), $size['text'], 700, self::TEXT, $x, $width, $space - $this->height($blocks), 2, $size['gap'] * 0.6);

        if ($lead !== null) {
            $blocks[] = $lead;
        }

        $grid = $this->grid($drawing, (array) ($slide->values['heatmap'] ?? []), $size, $x, $width, min($size['heatmap'], $space - $this->height($blocks)));

        if ($grid !== null) {
            $blocks[] = $grid;
        }

        $rest = $this->paragraphs($drawing, array_slice($slide->lines, 1), $size['text'] * 0.85, 400, self::MUTED, $x, $width, $space - $this->height($blocks), max(1, $size['lines'] - 2));

        return $rest === null ? $blocks : [...$blocks, $rest];
    }

    /**
     * A list; a line that starts with a number gets the number in color.
     *
     * @param  array<string, int|float>  $size
     * @return list<Block>
     */
    private function listing(Drawing $drawing, Slide $slide, array $size, float $x, float $width, float $space): array
    {
        $blocks = [$this->title($drawing, $slide->title, $size, $x, $width)];
        // A footnote, such as "not an audit", is small text under the list.
        $footnote = is_string($slide->values['footnote'] ?? null) ? $slide->values['footnote'] : null;
        $lines = $footnote === null ? $slide->lines : array_values(array_filter($slide->lines, static fn (string $line): bool => $line !== $footnote));
        $note = $footnote === null ? null : $this->paragraphs($drawing, [$footnote], $size['text'] * 0.6, 400, self::MUTED, $x, $width, $space, 3);
        $space -= $this->height($blocks) + ($note === null ? 0 : $note->height + $size['gap'] * 0.5);
        $fontSize = (float) $size['item'];
        $lineHeight = 1.25;
        $itemGap = $fontSize * 0.45;
        $moreSize = $size['text'] * 0.85;
        $moreHeight = $itemGap + $moreSize * 1.3;
        $items = [];
        $used = 0.0;

        foreach ($lines as $line) {
            $item = $this->item($line, $fontSize, $width);
            $height = count($item['lines']) * $fontSize * $lineHeight + ($items === [] ? 0 : $itemGap);

            if ($item['lines'] === [] || $used + $height > $space) {
                break;
            }

            $items[] = $item + ['height' => $height];
            $used += $height;
        }

        $hidden = count($lines) - count($items);

        // "+ 2 more" needs its own line.
        while ($hidden > 0 && count($items) > 1 && $used + $moreHeight > $space) {
            $used -= array_pop($items)['height'];
            $hidden++;
        }

        if ($items === []) {
            return $note === null ? $blocks : [...$blocks, $note];
        }

        $more = $hidden > 0 && $used + $moreHeight <= $space ? $this->t('more', ['n' => (string) $hidden]) : null;

        $blocks[] = new Block($used + ($more !== null ? $moreHeight : 0), function (float $top) use ($drawing, $items, $more, $x, $fontSize, $lineHeight, $itemGap, $moreSize): void {
            $y = $top;

            foreach ($items as $index => $item) {
                $y += $index > 0 ? $itemGap : 0;
                $baseline = $y + $fontSize * ($lineHeight / 2 + 0.36);

                if ($item['number'] !== null) {
                    $drawing->text($x, $baseline, $item['number'], $fontSize, 900, self::GRADIENT);
                } else {
                    $drawing->shape('rect', [
                        'x' => $x,
                        'y' => $baseline - $fontSize * 0.7,
                        'width' => $fontSize * 0.16,
                        'height' => $fontSize * 0.7,
                        'rx' => $fontSize * 0.08,
                        'fill' => self::ACCENT,
                    ]);
                }

                foreach ($item['lines'] as $line) {
                    $drawing->text($x + $item['indent'], $y + $fontSize * ($lineHeight / 2 + 0.36), $line, $fontSize, 700, self::TEXT);
                    $y += $fontSize * $lineHeight;
                }
            }

            if ($more !== null) {
                $drawing->text($x, $y + $itemGap + $moreSize * (0.65 + 0.36), $more, $moreSize, 400, self::MUTED);
            }
        }, $note === null ? 0.0 : $size['gap'] * 0.5);

        return $note === null ? $blocks : [...$blocks, $note];
    }

    /**
     * @return array{number: string|null, indent: float, lines: list<string>}
     */
    private function item(string $line, float $fontSize, float $width): array
    {
        if (preg_match('/^(~?\d[\d,.]*[×%]?)\s+(\S.*)$/u', $line, $match) === 1) {
            $indent = $this->metrics->width($match[1], $fontSize, 900) + $fontSize * 0.3;

            return ['number' => $match[1], 'indent' => $indent, 'lines' => $this->metrics->wrap($match[2], $fontSize, $width - $indent, 700, 2)];
        }

        $indent = $fontSize * 0.5;

        return ['number' => null, 'indent' => $indent, 'lines' => $this->metrics->wrap($line, $fontSize, $width - $indent, 700, 2)];
    }

    /**
     * @param  array<string, int|float>  $size
     * @return list<Block>
     */
    private function badges(Drawing $drawing, Slide $slide, array $size, float $x, float $width, float $space): array
    {
        $blocks = [$this->title($drawing, $slide->title, $size, $x, $width)];
        $space -= $this->height($blocks);
        $nameSize = (float) $size['text'];
        $textSize = $size['text'] * 0.78;
        $padding = $size['text'] * 0.55;
        $icon = $nameSize * 1.5;
        $textX = $x + $padding + $icon + $padding * 0.9;
        $textWidth = $width - ($textX - $x) - $padding;
        $boxGap = $size['gap'] * 0.4;
        $boxes = [];
        $used = 0.0;

        foreach (array_slice((array) ($slide->values['badges'] ?? []), 0, 3) as $badge) {
            if (! is_array($badge)) {
                continue;
            }

            $lines = $this->metrics->wrap((string) ($badge['text'] ?? ''), $textSize, $textWidth, 400, 2);
            $content = $nameSize * 1.2 + count($lines) * $textSize * 1.3;
            $height = max($icon, $content) + $padding * 2;
            $extra = $height + ($boxes === [] ? 0 : $boxGap);

            if ($used + $extra > $space) {
                break;
            }

            $boxes[] = [
                'name' => $this->metrics->ellipsize((string) ($badge['name'] ?? ''), $nameSize, 700, $textWidth * TextMetrics::SAFETY),
                'lines' => $lines,
                'height' => $height,
                'content' => $content,
            ];
            $used += $extra;
        }

        if ($boxes === []) {
            return $blocks;
        }

        $blocks[] = new Block($used, function (float $top) use ($drawing, $boxes, $x, $width, $padding, $icon, $textX, $nameSize, $textSize, $boxGap): void {
            $y = $top;

            foreach ($boxes as $index => $box) {
                $y += $index > 0 ? $boxGap : 0;
                $drawing->shape('rect', [
                    'x' => $x,
                    'y' => $y,
                    'width' => $width,
                    'height' => $box['height'],
                    'rx' => $padding * 0.8,
                    'fill' => '#ffffff',
                    'fill-opacity' => 0.07,
                    'stroke' => '#ffffff',
                    'stroke-opacity' => 0.16,
                    'stroke-width' => max(1.0, $nameSize * 0.04),
                ]);

                $centerX = $x + $padding + $icon / 2;
                $centerY = $y + $box['height'] / 2;
                $drawing->shape('circle', ['cx' => $centerX, 'cy' => $centerY, 'r' => $icon / 2, 'fill' => self::GRADIENT]);
                $drawing->shape('path', ['d' => $this->star($centerX, $centerY, $icon * 0.3, $icon * 0.12), 'fill' => '#1b0d08', 'fill-opacity' => 0.85]);

                $line = $y + ($box['height'] - $box['content']) / 2;
                $drawing->text($textX, $line + $nameSize * (0.6 + 0.36), $box['name'], $nameSize, 700, self::TEXT);
                $line += $nameSize * 1.2;

                foreach ($box['lines'] as $text) {
                    $drawing->text($textX, $line + $textSize * (0.65 + 0.36), $text, $textSize, 400, self::MUTED);
                    $line += $textSize * 1.3;
                }

                $y += $box['height'];
            }
        });

        return $blocks;
    }

    /**
     * @param  array<string, int|float>  $size
     * @return list<Block>
     */
    private function intro(Drawing $drawing, Slide $slide, array $size, float $x, float $width, float $space): array
    {
        $project = trim((string) ($slide->values['project'] ?? ''));
        $period = is_array($slide->values['period'] ?? null) ? trim((string) ($slide->values['period']['label'] ?? '')) : '';
        $blocks = array_values(array_filter([
            $this->hero($drawing, $project !== '' ? $project : $slide->title, $size['hero'], $size['hero'] * 0.45, 900, self::TEXT, $x, $width, 3, $size['gap'] * 0.3),
            $period !== '' ? $this->hero($drawing, $this->t('intro', ['period' => $period]), $size['hero'] * 0.8, $size['hero'] * 0.4, 900, self::GRADIENT, $x, $width, 2, $size['gap'] * 0.7) : null,
        ]));
        $range = $this->paragraphs($drawing, $slide->lines, $size['text'], 400, self::MUTED, $x, $width, $space - $this->height($blocks), 2);

        return $range === null ? $blocks : [...$blocks, $range];
    }

    /**
     * @param  array<string, int|float>  $size
     * @return list<Block>
     */
    private function outro(Drawing $drawing, Slide $slide, array $size, float $x, float $width, float $space): array
    {
        $title = $this->hero($drawing, $slide->title, $size['hero'], $size['hero'] * 0.45, 900, self::TEXT, $x, $width, 3, $size['gap'] * 0.6);
        $blocks = $title === null ? [] : [$title];

        // The outro's line is "Made with Laravel Wrapped": branding too.
        if (! $this->branding) {
            return $blocks;
        }

        $lines = $this->paragraphs($drawing, $slide->lines, $size['text'], 400, self::MUTED, $x, $width, $space - $this->height($blocks), 2, $size['gap'] * 0.4);

        if ($lines !== null) {
            $blocks[] = $lines;
        }

        $hashtag = $this->hero($drawing, $this->t('hashtag'), $size['text'] * 1.2, $size['text'] * 0.8, 700, self::GRADIENT, $x, $width, 1, 0);

        if ($hashtag !== null && $hashtag->height <= $space - $this->height($blocks)) {
            $blocks[] = $hashtag;
        }

        return $blocks;
    }

    /**
     * "Acme Shop · 2026 so far" at the top.
     */
    private function header(Drawing $drawing, string $project, string $period, float $x, float $baseline, float $size, float $width): void
    {
        $rest = $period !== '' ? ' · '.$period : '';
        $restWidth = $this->metrics->width($rest, $size, 400);
        $name = $this->metrics->ellipsize($project, $size, 700, max($size, $width * TextMetrics::SAFETY - $restWidth));

        $drawing->spans($x, $baseline, $size, [[$name, 700, self::TEXT], [$rest, 400, self::MUTED]]);
    }

    /**
     * "Laravel Wrapped" and the package link at the bottom, on one line
     * when both fit. Returns the height it takes.
     */
    private function footer(Drawing $drawing, float $x, float $baseline, float $size, float $width): float
    {
        $brand = $this->t('brand');
        $url = (string) preg_replace('#^https?://#', '', Wrapped::REPOSITORY_URL);
        $mark = $size * 0.85;
        $brandX = $x + $mark + $size * 0.45;
        $brandRight = $brandX + $this->metrics->width($brand, $size, 700);
        $oneLine = $brandRight - $x + $size * 1.2 + $this->metrics->width($url, $size, 400) <= $width * TextMetrics::SAFETY;
        $brandBaseline = $oneLine ? $baseline : $baseline - $size * 1.4;

        $drawing->shape('rect', [
            'x' => $x,
            'y' => $brandBaseline - $size * 0.36 - $mark / 2,
            'width' => $mark,
            'height' => $mark,
            'rx' => $mark * 0.3,
            'fill' => self::GRADIENT,
        ]);
        $drawing->text($brandX, $brandBaseline, $brand, $size, 700, self::TEXT);

        if ($oneLine) {
            $drawing->text($x + $width, $baseline, $url, $size, 400, self::MUTED, ['text-anchor' => 'end']);

            return $size;
        }

        $drawing->text($x, $baseline, $url, $size, 400, self::MUTED);

        return $size * 2.4;
    }

    /**
     * @param  array<string, int|float>  $size
     */
    private function title(Drawing $drawing, string $title, array $size, float $x, float $width): Block
    {
        $text = mb_strtoupper(trim($title));
        $fontSize = $this->metrics->fit($text, $width, $size['title'], $size['title'] * 0.6, 700, $size['title'] * 0.05);
        $text = $this->metrics->ellipsize($text, $fontSize, 700, $width * TextMetrics::SAFETY - mb_strlen($text) * $fontSize * 0.05);

        return new Block($fontSize * 1.2, function (float $top) use ($drawing, $text, $fontSize, $x): void {
            $drawing->text($x, $top + $fontSize * 0.96, $text, $fontSize, 700, self::MUTED, ['letter-spacing' => $fontSize * 0.05]);
        }, $size['gap'] * 0.45);
    }

    /**
     * The big number, as large as fits on one line.
     *
     * @param  array<string, int|float>  $size
     */
    private function headline(Drawing $drawing, string $headline, array $size, float $x, float $width): Block
    {
        $fontSize = $this->metrics->fit($headline, $width, $size['headline'], $size['headline_min'], 900);
        $text = $this->metrics->ellipsize($headline, $fontSize, 900, $width * TextMetrics::SAFETY);

        // Capitals and digits start just below the top; a comma or "y" ends inside the block.
        return new Block($fontSize * 1.06, function (float $top) use ($drawing, $text, $fontSize, $x): void {
            $drawing->text($x, $top + $fontSize * 0.8, $text, $fontSize, 900, self::GRADIENT, ['letter-spacing' => $fontSize * -0.02]);
        }, $size['gap'] * 0.45);
    }

    /**
     * Large text on at most $maxLines lines. The longest word sets the
     * largest size; fewer lines win while their size stays above 72% of
     * the largest, so "Acme Shop" stays on one line.
     */
    private function hero(Drawing $drawing, string $text, float $maxSize, float $minSize, int $weight, string $fill, float $x, float $width, int $maxLines, float $gap): ?Block
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        $largest = $maxSize;

        foreach (preg_split('/\s+/u', $text) ?: [] as $word) {
            $largest = min($largest, $this->metrics->fit($word, $width, $largest, $minSize, $weight));
        }

        $fontSize = $largest;

        for ($lines = 1; $lines <= $maxLines; $lines++) {
            $fontSize = $largest;

            while ($fontSize > $minSize && count($this->metrics->wrap($text, $fontSize, $width, $weight)) > $lines) {
                $fontSize = max($minSize, floor($fontSize * 0.96));
            }

            if ($fontSize >= $largest * 0.72 && count($this->metrics->wrap($text, $fontSize, $width, $weight)) <= $lines) {
                break;
            }
        }

        $lines = $this->metrics->wrap($text, $fontSize, $width, $weight, $maxLines);
        $lineHeight = 1.08;

        return new Block(count($lines) * $fontSize * $lineHeight, function (float $top) use ($drawing, $lines, $fontSize, $lineHeight, $weight, $fill, $x): void {
            foreach ($lines as $index => $line) {
                $baseline = $top + $index * $fontSize * $lineHeight + $fontSize * ($lineHeight / 2 + 0.36);
                $drawing->text($x, $baseline, $line, $fontSize, $weight, $fill, ['letter-spacing' => $fontSize * -0.02]);
            }
        }, $gap);
    }

    /**
     * The slide's lines, each wrapped to at most three lines, for as many
     * as fit in $space and $maxLines.
     *
     * @param  list<string>  $lines
     */
    private function paragraphs(Drawing $drawing, array $lines, float $fontSize, int $weight, string $fill, float $x, float $width, float $space, int $maxLines, float $gap = 0.0): ?Block
    {
        $lineHeight = 1.3;
        $paragraphGap = $fontSize * 0.4;
        $kept = [];
        $height = 0.0;
        $count = 0;

        foreach ($lines as $line) {
            $wrapped = $this->metrics->wrap($line, $fontSize, $width, $weight, 3);

            if ($wrapped === []) {
                continue;
            }

            $extra = count($wrapped) * $fontSize * $lineHeight + ($kept === [] ? 0 : $paragraphGap);

            if ($height + $extra > $space || $count + count($wrapped) > $maxLines) {
                break;
            }

            $kept[] = $wrapped;
            $height += $extra;
            $count += count($wrapped);
        }

        if ($kept === []) {
            return null;
        }

        return new Block($height, function (float $top) use ($drawing, $kept, $fontSize, $lineHeight, $paragraphGap, $weight, $fill, $x): void {
            $y = $top;

            foreach ($kept as $index => $wrapped) {
                $y += $index > 0 ? $paragraphGap : 0;

                foreach ($wrapped as $line) {
                    $drawing->text($x, $y + $fontSize * ($lineHeight / 2 + 0.36), $line, $fontSize, $weight, $fill);
                    $y += $fontSize * $lineHeight;
                }
            }
        }, $gap);
    }

    /**
     * Commits by weekday (rows, Monday first) and hour (columns).
     *
     * @param  array<mixed>  $heatmap
     * @param  array<string, int|float>  $size
     */
    private function grid(Drawing $drawing, array $heatmap, array $size, float $x, float $width, float $maxHeight): ?Block
    {
        $rows = array_map(static fn ($hours): array => array_map('intval', array_values((array) $hours)), array_values($heatmap));

        if (count($rows) !== 7) {
            return null;
        }

        $max = 0;

        foreach ($rows as $hours) {
            $max = max($max, 0, ...$hours);
        }

        $label = floor($size['text'] * 0.6 + 0.5);
        $labelWidth = 0.0;

        foreach (self::DAYS as $day) {
            $labelWidth = max($labelWidth, $this->metrics->width($day, $label, 400));
        }

        $labelWidth += $label * 0.6;
        $pitchX = ($width - $labelWidth) / 24;
        $hoursHeight = $label * 1.7;
        // Taller cells on a phone story, where there is room.
        $pitchY = min($pitchX * $size['cell'], ($maxHeight - $hoursHeight) / 7);

        if ($pitchY < 4) {
            return null;
        }

        $cellWidth = $pitchX * 0.84;
        $cellHeight = $pitchY * 0.84;
        $radius = min($cellWidth, $cellHeight) * 0.2;

        return new Block(7 * $pitchY + $hoursHeight, function (float $top) use ($drawing, $rows, $max, $label, $labelWidth, $pitchX, $pitchY, $cellWidth, $cellHeight, $radius, $x): void {
            foreach ($rows as $day => $hours) {
                $y = $top + $day * $pitchY;
                $drawing->text($x, $y + $cellHeight / 2 + $label * 0.36, self::DAYS[$day], $label, 400, self::MUTED);

                for ($hour = 0; $hour < 24; $hour++) {
                    $count = $hours[$hour] ?? 0;
                    $drawing->shape('rect', [
                        'x' => $x + $labelWidth + $hour * $pitchX,
                        'y' => $y,
                        'width' => $cellWidth,
                        'height' => $cellHeight,
                        'rx' => $radius,
                        'fill' => $count > 0 ? self::ACCENT : '#ffffff',
                        'fill-opacity' => $count > 0 && $max > 0 ? 0.15 + 0.85 * $count / $max : 0.06,
                    ]);
                }
            }

            foreach ([0, 6, 12, 18, 23] as $hour) {
                $drawing->text($x + $labelWidth + $hour * $pitchX + $cellWidth / 2, $top + 7 * $pitchY + $label * 1.25, (string) $hour, $label, 400, self::MUTED, ['text-anchor' => 'middle']);
            }
        }, $size['gap'] * 0.6);
    }

    /**
     * A five-pointed star centered on ($x, $y).
     */
    private function star(float $x, float $y, float $outer, float $inner): string
    {
        $points = [];

        for ($point = 0; $point < 10; $point++) {
            $radius = $point % 2 === 0 ? $outer : $inner;
            $angle = -M_PI / 2 + $point * M_PI / 5;
            $points[] = Svg::number($x + $radius * cos($angle)).' '.Svg::number($y + $radius * sin($angle));
        }

        return 'M'.implode(' L', $points).' Z';
    }

    /**
     * Stacks the blocks between $top and $bottom, a little above the middle.
     *
     * @param  list<Block>  $blocks
     */
    private function place(array $blocks, float $top, float $bottom): void
    {
        if ($blocks === []) {
            return;
        }

        $total = $this->height($blocks) - $blocks[count($blocks) - 1]->gap;
        $y = $top + max(0.0, ($bottom - $top - $total) * 0.45);

        foreach ($blocks as $block) {
            $block->draw($y);
            $y += $block->height + $block->gap;
        }
    }

    /**
     * @param  list<Block>  $blocks
     */
    private function height(array $blocks): float
    {
        $height = 0.0;

        foreach ($blocks as $block) {
            $height += $block->height + $block->gap;
        }

        return $height;
    }

    private function document(Drawing $drawing, CardFormat $format, string $label): string
    {
        $css = [];

        foreach ($drawing->texts() as $weight => $text) {
            $css[] = $this->fonts->css($text, [$weight]);
        }

        $css[] = 'text{font-family:'.Fonts::STACK.'}';
        $width = $format->width();
        $height = $format->height();

        return implode("\n", [
            '<?xml version="1.0" encoding="UTF-8"?>',
            sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%2$d" viewBox="0 0 %1$d %2$d" role="img" aria-labelledby="w-title">', $width, $height),
            '<title id="w-title">'.Svg::escape($label).'</title>',
            '<defs>',
            '<style>'.implode("\n", $css).'</style>',
            '<linearGradient id="w-bg" x1="0" y1="0" x2="0.35" y2="1"><stop offset="0" stop-color="#2a1f5e"/><stop offset="0.55" stop-color="#12132a"/><stop offset="1" stop-color="#3b1420"/></linearGradient>',
            '<radialGradient id="w-glow-a" cx="0.9" cy="0.05" r="0.7"><stop offset="0" stop-color="#7c5cff" stop-opacity="0.32"/><stop offset="1" stop-color="#7c5cff" stop-opacity="0"/></radialGradient>',
            '<radialGradient id="w-glow-b" cx="0.05" cy="1" r="0.75"><stop offset="0" stop-color="#ff6b4a" stop-opacity="0.22"/><stop offset="1" stop-color="#ff6b4a" stop-opacity="0"/></radialGradient>',
            '<linearGradient id="w-accent" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#ff6b4a"/><stop offset="1" stop-color="#ffb36b"/></linearGradient>',
            '</defs>',
            sprintf('<rect width="%d" height="%d" fill="url(#w-bg)"/>', $width, $height),
            sprintf('<rect width="%d" height="%d" fill="url(#w-glow-a)"/>', $width, $height),
            sprintf('<rect width="%d" height="%d" fill="url(#w-glow-b)"/>', $width, $height),
            $drawing->markup(),
            '</svg>',
            '',
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        return ($this->translate)($key, $replace);
    }
}
