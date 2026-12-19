<?php

namespace Jtargosz\Wrapped\Cards;

/**
 * Text widths in Inter from measured advance widths
 * (resources/data/inter-metrics.php), for wrapping and fitting card text.
 * Kerning is left out, so callers keep a small margin.
 */
final class TextMetrics
{
    /** Width of characters that are not in the table: emoji, CJK, symbols. */
    private const UNKNOWN = 1000;

    /** Share of the box that text may fill, for kerning and rounding. */
    public const SAFETY = 0.96;

    /** @var array<int, array<int, int>> weight => code point => width per 1000 */
    private array $widths = [];

    private static ?self $default = null;

    /**
     * @param  array<string, mixed>  $data  the contents of inter-metrics.php
     */
    public function __construct(array $data)
    {
        $blocks = (array) ($data['blocks'] ?? []);

        foreach ((array) ($data['widths'] ?? []) as $weight => $list) {
            $values = array_map('intval', explode(',', rtrim((string) $list, ',')));
            $index = 0;
            $table = [];

            foreach ($blocks as [$from, $to]) {
                for ($codePoint = (int) $from; $codePoint <= (int) $to; $codePoint++) {
                    $table[$codePoint] = $values[$index++] ?? self::UNKNOWN;
                }
            }

            $this->widths[(int) $weight] = $table;
        }
    }

    public static function inter(): self
    {
        return self::$default ??= new self(require __DIR__.'/../../resources/data/inter-metrics.php');
    }

    /**
     * Width of $text in pixels at $size.
     */
    public function width(string $text, float $size, int $weight = 400, float $letterSpacing = 0.0): float
    {
        $table = $this->widths[$this->nearestWeight($weight)] ?? [];
        $units = 0;
        $count = 0;

        foreach (mb_str_split($text) as $character) {
            // An invalid byte gives false, which counts as 0: unknown, so wide.
            $codePoint = (int) mb_ord($character);
            $count++;

            $units += $table[$codePoint] ?? ($this->isCombining($codePoint) ? 0 : self::UNKNOWN);
        }

        return $units / 1000 * $size + max(0, $count - 1) * $letterSpacing;
    }

    /**
     * Splits $text into lines no wider than $maxWidth. Words longer than a
     * line are broken; past $maxLines the last line ends with "…".
     *
     * @return list<string>
     */
    public function wrap(string $text, float $size, float $maxWidth, int $weight = 400, int $maxLines = PHP_INT_MAX): array
    {
        $limit = $maxWidth * self::SAFETY;
        $lines = [];
        $current = '';

        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            if ($word === '') {
                continue;
            }

            $candidate = $current === '' ? $word : $current.' '.$word;

            if ($this->width($candidate, $size, $weight) <= $limit) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $lines[] = $current;
            }

            // A word that does not fit on a line of its own is broken.
            while ($this->width($word, $size, $weight) > $limit && mb_strlen($word) > 1) {
                $piece = $this->breakWord($word, $size, $weight, $limit);
                $lines[] = $piece;
                $word = mb_substr($word, mb_strlen($piece));
            }

            $current = $word;
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        if (count($lines) <= $maxLines) {
            return $lines;
        }

        $kept = array_slice($lines, 0, $maxLines);
        $kept[$maxLines - 1] = $this->ellipsize($kept[$maxLines - 1].' '.$lines[$maxLines], $size, $weight, $limit);

        return $kept;
    }

    /**
     * The largest size, at most $maxSize, at which $text fits on one line.
     */
    public function fit(string $text, float $maxWidth, float $maxSize, float $minSize, int $weight = 400, float $letterSpacing = 0.0): float
    {
        $width = $this->width($text, $maxSize, $weight, $letterSpacing);
        $limit = $maxWidth * self::SAFETY;

        if ($width <= $limit || $width <= 0) {
            return $maxSize;
        }

        return max($minSize, floor($maxSize * $limit / $width));
    }

    /**
     * $text cut to fit $maxWidth, ending with "…" when cut.
     */
    public function ellipsize(string $text, float $size, int $weight, float $maxWidth): string
    {
        if ($this->width($text, $size, $weight) <= $maxWidth) {
            return $text;
        }

        $cut = $this->fitPrefix($text, $size, $weight, $maxWidth - $this->width('…', $size, $weight));

        return rtrim($cut, ' ,.;:–-').'…';
    }

    /**
     * The start of a too long word that fits $maxWidth. File paths and
     * package names break after "/", "\", "-" or "_" when one of them is
     * past the first 40% of the piece.
     */
    private function breakWord(string $word, float $size, int $weight, float $maxWidth): string
    {
        $prefix = $this->fitPrefix($word, $size, $weight, $maxWidth);
        $length = mb_strlen($prefix);

        for ($keep = $length; $keep >= max(2, (int) ceil($length * 0.4)); $keep--) {
            if (in_array(mb_substr($prefix, $keep - 1, 1), ['/', '\\', '-', '_'], true)) {
                return mb_substr($prefix, 0, $keep);
            }
        }

        return $prefix;
    }

    private function fitPrefix(string $text, float $size, int $weight, float $maxWidth): string
    {
        $characters = mb_str_split($text);
        $prefix = '';

        foreach ($characters as $character) {
            if ($prefix !== '' && $this->width($prefix.$character, $size, $weight) > $maxWidth) {
                break;
            }

            $prefix .= $character;
        }

        return $prefix;
    }

    private function nearestWeight(int $weight): int
    {
        $best = 400;

        foreach (array_keys($this->widths) as $candidate) {
            if (abs($candidate - $weight) < abs($best - $weight) || ! isset($this->widths[$best])) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private function isCombining(int $codePoint): bool
    {
        return ($codePoint >= 0x0300 && $codePoint <= 0x036F) || ($codePoint >= 0xFE00 && $codePoint <= 0xFE0F) || $codePoint === 0x200D;
    }
}
