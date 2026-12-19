<?php

namespace Jtargosz\Wrapped\Console;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Small formatting helpers. Illuminate\Support\Number exists only from
 * Laravel 11, so numbers are formatted here.
 */
final class Format
{
    private const WEEKDAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public static function number(int|float $value): string
    {
        return number_format($value, is_float($value) && floor($value) !== $value ? 1 : 0);
    }

    /**
     * "38%"; a share above zero that rounds to 0 is "<1%" (2 of 2,225
     * commits in Firefly III), never "0%".
     */
    public static function percent(float $share): string
    {
        if ($share > 0 && round($share * 100) < 1) {
            return '<1%';
        }

        return (string) round($share * 100).'%';
    }

    /**
     * "98.7%" with one decimal; never "100%" for less than all.
     */
    public static function share(float $share): string
    {
        $percent = round($share * 100, 1);

        if ($share < 1 && $percent >= 100) {
            $percent = 99.9;
        }

        return rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.').'%';
    }

    public static function plural(int $count, string $singular, ?string $plural = null): string
    {
        return self::number($count).' '.($count === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    /**
     * "20 Mar 2026" from "2026-03-20".
     */
    public static function day(string $date): string
    {
        return self::parse($date)?->format('j M Y') ?? $date;
    }

    /**
     * "March 2026" from "2026-03".
     */
    public static function month(string $month): string
    {
        return self::parse($month.'-01')?->format('F Y') ?? $month;
    }

    /**
     * "2 Mar – 15 Mar 2026", or with both years when they differ.
     */
    public static function range(string $from, string $to): string
    {
        $start = self::parse($from);
        $end = self::parse($to);

        if ($start === null || $end === null) {
            return $from.' – '.$to;
        }

        if ($from === $to) {
            return $end->format('j M Y');
        }

        return $start->format($start->format('Y') === $end->format('Y') ? 'j M' : 'j M Y').' – '.$end->format('j M Y');
    }

    public static function weekday(int $day): string
    {
        return self::WEEKDAYS[$day] ?? (string) $day;
    }

    public static function hour(int $hour): string
    {
        return sprintf('%02d:00', $hour);
    }

    private static function parse(string $date): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));

        return $parsed === false ? null : $parsed;
    }
}
