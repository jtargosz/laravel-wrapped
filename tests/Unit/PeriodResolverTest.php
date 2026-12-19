<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Period\InvalidPeriod;
use Jtargosz\Wrapped\Period\Period;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Support\FixedClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PeriodResolverTest extends TestCase
{
    #[DataProvider('defaults')]
    public function test_default_period_looks_back_until_15_january(string $now, string $from, string $to, string $key, string $label): void
    {
        $period = $this->resolver($now)->resolve();

        $this->assertSame($from, $period->fromDate());
        $this->assertSame($to, $period->toDate());
        $this->assertSame($key, $period->key());
        $this->assertSame($label, $period->label());
    }

    /**
     * @return array<string, array{string, string, string, string, string}>
     */
    public static function defaults(): array
    {
        return [
            'mid December' => ['2026-12-15 10:00:00', '2026-01-01', '2026-12-15', '2026', '2026 so far'],
            'New Year\'s Eve' => ['2026-12-31 23:59:00', '2026-01-01', '2026-12-31', '2026', '2026'],
            'New Year\'s Day' => ['2027-01-01 00:05:00', '2026-01-01', '2026-12-31', '2026', '2026'],
            '15 January' => ['2027-01-15 23:59:59', '2026-01-01', '2026-12-31', '2026', '2026'],
            '16 January' => ['2027-01-16 00:00:00', '2027-01-01', '2027-01-16', '2027', '2027 so far'],
            'summer' => ['2026-07-04 12:00:00', '2026-01-01', '2026-07-04', '2026', '2026 so far'],
        ];
    }

    public function test_today_comes_from_the_clock_in_its_own_timezone(): void
    {
        // 23:30 in Warsaw is already 31 December there, whatever UTC says.
        $period = $this->resolver('2026-12-31 23:30:00 +01:00')->resolve();

        $this->assertSame('2026-12-31', $period->toDate());
    }

    public function test_past_year_is_the_whole_year(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve('2025');

        $this->assertSame('2025-01-01', $period->fromDate());
        $this->assertSame('2025-12-31', $period->toDate());
        $this->assertSame(2025, $period->year);
        $this->assertSame('2025', $period->label());
        $this->assertSame('1 Jan – 31 Dec 2025', $period->rangeLabel());
        $this->assertSame(365, $period->days());
    }

    public function test_current_year_runs_to_today(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve('2026');

        $this->assertSame('2026-12-15', $period->toDate());
        $this->assertTrue($period->isYearToDate());
    }

    public function test_range_without_to_runs_to_today(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve(null, '2026-06-01');

        $this->assertSame('2026-06-01', $period->fromDate());
        $this->assertSame('2026-12-15', $period->toDate());
        $this->assertNull($period->year);
        $this->assertSame('2026-06-01_2026-12-15', $period->key());
        $this->assertSame('1 Jun – 15 Dec 2026', $period->label());
    }

    public function test_range_without_from_starts_on_1_january_of_the_end_year(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve(null, null, '2025-06-30');

        $this->assertSame('2025-01-01', $period->fromDate());
        $this->assertSame('2025-06-30', $period->toDate());
        $this->assertNull($period->year);
    }

    public function test_range_across_years_shows_both_years(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve(null, '2025-11-01', '2026-02-28');

        $this->assertSame('1 Nov 2025 – 28 Feb 2026', $period->label());
        $this->assertSame(120, $period->days());
    }

    public function test_range_of_a_whole_year_counts_as_that_year(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve(null, '2025-01-01', '2025-12-31');

        $this->assertSame(2025, $period->year);
        $this->assertSame('2025', $period->key());
    }

    public function test_end_in_the_future_is_capped_to_today(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve(null, '2026-01-01', '2026-12-31');

        $this->assertTrue($period->capped);
        $this->assertSame('2026-12-15', $period->toDate());
        $this->assertSame(2026, $period->year);
    }

    #[DataProvider('invalid')]
    public function test_invalid_options_are_rejected(?string $year, ?string $from, ?string $to, string $message): void
    {
        $this->expectException(InvalidPeriod::class);
        $this->expectExceptionMessage($message);

        $this->resolver('2026-12-15 10:00:00')->resolve($year, $from, $to);
    }

    /**
     * @return array<string, array{string|null, string|null, string|null, string}>
     */
    public static function invalid(): array
    {
        return [
            'year as words' => ['last', null, null, '--year must be a year like 2026'],
            'two-digit year' => ['26', null, null, '--year must be a year like 2026'],
            'future year' => ['2027', null, null, '--year=2027 is in the future'],
            'year before 1970' => ['1969', null, null, '--year must be 1970 or later'],
            'month 13' => [null, '2026-13-01', null, '--from must be a date like 2026-03-01'],
            '30 February' => [null, '2026-02-30', null, '--from must be a date like 2026-03-01'],
            'day first' => [null, null, '31-12-2026', '--to must be a date like 2026-03-01'],
            'from after to' => [null, '2026-06-01', '2026-05-01', '--from=2026-06-01 is after --to=2026-05-01'],
            'from in the future' => [null, '2027-01-01', null, '--from=2027-01-01 is in the future'],
            'year and range' => ['2026', '2026-01-01', null, 'Use either --year or --from/--to, not both.'],
        ];
    }

    public function test_blank_options_mean_the_default(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve(' ', '', null);

        $this->assertSame('2026', $period->key());
    }

    public function test_contains_compares_calendar_days(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve('2025');

        $this->assertTrue($period->contains('2025-01-01'));
        $this->assertTrue($period->contains('2025-12-31'));
        $this->assertFalse($period->contains('2024-12-31'));
        $this->assertFalse($period->contains('2026-01-01'));
    }

    public function test_array_form_has_the_key_and_label(): void
    {
        $period = $this->resolver('2026-12-15 10:00:00')->resolve();

        $this->assertSame([
            'from' => '2026-01-01',
            'to' => '2026-12-15',
            'year' => 2026,
            'key' => '2026',
            'label' => '2026 so far',
        ], $period->toArray());
        $this->assertInstanceOf(Period::class, $period);
    }

    private function resolver(string $now): PeriodResolver
    {
        return new PeriodResolver(FixedClock::at($now));
    }
}
