<?php

namespace Jtargosz\Wrapped\Period;

use DateTimeImmutable;
use DateTimeZone;
use Jtargosz\Wrapped\Support\Clock;

/**
 * Turns --year, --from and --to into a Period.
 *
 * Without options the period is this year up to today. Until 15 January
 * it is the whole previous year, because that is when people look back.
 */
final class PeriodResolver
{
    /** The last day of January that still defaults to the previous year. */
    public const LOOK_BACK_UNTIL_DAY = 15;

    private const FIRST_YEAR = 1970;

    public function __construct(private Clock $clock) {}

    /**
     * @throws InvalidPeriod
     */
    public function resolve(?string $year = null, ?string $from = null, ?string $to = null): Period
    {
        $year = $this->blankToNull($year);
        $from = $this->blankToNull($from);
        $to = $this->blankToNull($to);
        $today = $this->today();

        if ($year !== null && ($from !== null || $to !== null)) {
            throw new InvalidPeriod('Use either --year or --from/--to, not both.');
        }

        if ($year !== null) {
            return $this->year($year, $today);
        }

        if ($from !== null || $to !== null) {
            return $this->range($from, $to, $today);
        }

        $current = (int) $today->format('Y');

        if ((int) $today->format('n') === 1 && (int) $today->format('j') <= self::LOOK_BACK_UNTIL_DAY) {
            return $this->wholeYear($current - 1);
        }

        return new Period($this->date($current.'-01-01'), $today, $current);
    }

    private function year(string $value, DateTimeImmutable $today): Period
    {
        if (preg_match('/^\d{4}$/', $value) !== 1) {
            throw new InvalidPeriod(sprintf('--year must be a year like 2026, "%s" is not.', $value));
        }

        $year = (int) $value;
        $current = (int) $today->format('Y');

        if ($year < self::FIRST_YEAR) {
            throw new InvalidPeriod(sprintf('--year must be %d or later.', self::FIRST_YEAR));
        }

        if ($year > $current) {
            throw new InvalidPeriod(sprintf('--year=%d is in the future.', $year));
        }

        if ($year === $current) {
            return new Period($this->date($year.'-01-01'), $today, $year);
        }

        return $this->wholeYear($year);
    }

    private function range(?string $from, ?string $to, DateTimeImmutable $today): Period
    {
        $end = $to !== null ? $this->parse('--to', $to) : $today;
        $start = $from !== null ? $this->parse('--from', $from) : $this->date($end->format('Y').'-01-01');

        if ($start > $today) {
            throw new InvalidPeriod(sprintf('--from=%s is in the future.', $start->format('Y-m-d')));
        }

        if ($start > $end) {
            throw new InvalidPeriod(sprintf(
                '--from=%s is after --to=%s.',
                $start->format('Y-m-d'),
                $end->format('Y-m-d')
            ));
        }

        $capped = false;

        if ($end > $today) {
            $end = $today;
            $capped = true;
        }

        $year = null;
        $startYear = (int) $start->format('Y');

        if ($start->format('m-d') === '01-01' && (int) $end->format('Y') === $startYear
            && ($end->format('m-d') === '12-31' || $end == $today)) {
            $year = $startYear;
        }

        return new Period($start, $end, $year, $capped);
    }

    private function wholeYear(int $year): Period
    {
        return new Period($this->date($year.'-01-01'), $this->date($year.'-12-31'), $year);
    }

    private function parse(string $option, string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        // createFromFormat accepts 2026-02-30 and moves it to March; the
        // round trip catches that.
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidPeriod(sprintf('%s must be a date like 2026-03-01, "%s" is not.', $option, $value));
        }

        if ((int) $date->format('Y') < self::FIRST_YEAR) {
            throw new InvalidPeriod(sprintf('%s must be in %d or later.', $option, self::FIRST_YEAR));
        }

        return $date;
    }

    private function today(): DateTimeImmutable
    {
        return $this->date($this->clock->now()->format('Y-m-d'));
    }

    private function date(string $value): DateTimeImmutable
    {
        // A day without a timezone: midnight UTC is only a carrier for Y-m-d.
        return new DateTimeImmutable($value.' 00:00:00', new DateTimeZone('UTC'));
    }

    private function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
