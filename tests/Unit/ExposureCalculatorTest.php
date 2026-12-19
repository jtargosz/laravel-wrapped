<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Security\Advisory;
use Jtargosz\Wrapped\Security\ComposerVersions;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExposureCalculatorTest extends TestCase
{
    private const START = 'start-sha';

    public function test_patched_after_publication_counts_days_from_publication(): void
    {
        [$exposure] = $this->calculate([
            $this->interval('1.0.0', '2026-01-01', '2026-03-20', self::START, 's1'),
            $this->interval('1.0.1', '2026-03-20', null, 's1'),
        ], $this->advisory('<1.0.1', '2026-03-10'));

        $this->assertSame(ExposureCalculator::PATCHED, $exposure['status']);
        $this->assertSame(10, $exposure['daysToPatch']);
        $this->assertSame('update', $exposure['endedBy']);
        $this->assertSame('1.0.1', $exposure['endVersion']);
        $this->assertTrue($exposure['startedBefore']);
    }

    public function test_an_exposure_that_starts_after_publication_counts_from_its_start(): void
    {
        [$exposure] = $this->calculate([
            $this->interval('1.0.0', '2026-05-01', '2026-05-04', 's0', 's1'),
            $this->interval('1.0.1', '2026-05-04', null, 's1'),
        ], $this->advisory('<1.0.1', '2026-03-10'));

        $this->assertSame(3, $exposure['daysToPatch']);
        $this->assertFalse($exposure['startedBefore']);
    }

    public function test_patched_before_publication(): void
    {
        [$exposure] = $this->calculate([
            $this->interval('1.0.0', '2026-01-01', '2026-03-20', self::START, 's1'),
            $this->interval('1.0.1', '2026-03-20', null, 's1'),
        ], $this->advisory('<1.0.1', '2026-04-01'));

        $this->assertSame(ExposureCalculator::PATCHED_BEFORE, $exposure['status']);
        $this->assertSame(12, $exposure['daysAhead']);
        $this->assertNull($exposure['daysToPatch']);
    }

    public function test_open_exposure_runs_to_the_end_of_the_period(): void
    {
        [$exposure] = $this->calculate([
            $this->interval('1.0.0', '2026-01-01', null, self::START),
        ], $this->advisory('<1.0.1', '2026-12-09'));

        $this->assertSame(ExposureCalculator::OPEN, $exposure['status']);
        $this->assertNull($exposure['end']);
        $this->assertSame(6, $exposure['daysOpen']);
    }

    public function test_back_to_back_vulnerable_versions_are_one_exposure(): void
    {
        $exposures = $this->calculate([
            $this->interval('1.0.0', '2026-01-01', '2026-02-01', self::START, 's1'),
            $this->interval('1.0.5', '2026-02-01', '2026-03-01', 's1', 's2'),
            $this->interval('1.1.0', '2026-03-01', null, 's2'),
        ], $this->advisory('<1.1.0', '2026-01-15'));

        $this->assertCount(1, $exposures);
        $this->assertSame(['1.0.0', '1.0.5'], $exposures[0]['versions']);
        $this->assertSame('2026-03-01', $exposures[0]['end']);
        $this->assertSame(45, $exposures[0]['daysToPatch']);
    }

    public function test_removing_the_package_ends_the_exposure(): void
    {
        [$exposure] = $this->calculate([
            $this->interval('1.0.0', '2026-01-01', '2026-05-01', self::START, 's1'),
        ], $this->advisory('<2.0.0', '2026-04-01'));

        $this->assertSame(ExposureCalculator::PATCHED, $exposure['status']);
        $this->assertSame('removal', $exposure['endedBy']);
        $this->assertNull($exposure['endVersion']);
    }

    public function test_reintroduced_version_is_a_new_open_exposure(): void
    {
        $exposures = $this->calculate([
            $this->interval('1.0.0', '2026-01-01', '2026-02-01', self::START, 's1'),
            $this->interval('1.0.1', '2026-02-01', '2026-03-01', 's1', 's2'),
            $this->interval('1.0.0', '2026-03-01', null, 's2'),
        ], $this->advisory('<1.0.1', '2026-01-10'));

        $this->assertCount(2, $exposures);
        $this->assertSame(ExposureCalculator::PATCHED, $exposures[0]['status']);
        $this->assertSame(ExposureCalculator::OPEN, $exposures[1]['status']);

        $latest = ExposureCalculator::latest($exposures);
        $this->assertCount(1, $latest);
        $this->assertSame(ExposureCalculator::OPEN, $latest[0]['status']);
    }

    public function test_versions_the_advisory_does_not_hit_are_not_exposed(): void
    {
        $this->assertSame([], $this->calculate([
            $this->interval('2.0.0', '2026-01-01', null, self::START),
        ], $this->advisory('<1.0.1', '2026-03-10')));
    }

    /**
     * @param  list<array{0: string, 1: bool}>  $cases  version, affected
     */
    #[DataProvider('laravelRanges')]
    public function test_laravel_advisory_ranges(string $constraint, array $cases): void
    {
        foreach ($cases as [$version, $affected]) {
            $this->assertSame($affected, ComposerVersions::affects($constraint, $version), $version.' in '.$constraint);
        }
    }

    /**
     * @return array<string, array{string, list<array{0: string, 1: bool}>}>
     */
    public static function laravelRanges(): array
    {
        return [
            'two branches' => ['>=13.0.0,<13.46.0|<12.77.0', [
                ['v12.76.0', true], ['v12.77.0', false], ['v13.0.0', true], ['v13.45.0', true], ['v13.46.0', false], ['v11.9.0', true],
            ]],
            'lower bound' => ['>13.19.0,<13.45.0', [['v13.19.0', false], ['v13.19.1', true], ['v13.45.0', false]]],
            'branches are never matched' => ['<99.0.0', [['dev-main', false], ['13.x-dev', false]]],
            'unreadable constraint' => ['not a constraint', [['1.0.0', false]]],
        ];
    }

    public function test_fixed_in_is_the_upper_bound_of_the_matching_range(): void
    {
        $this->assertSame('13.46.0', ComposerVersions::fixedIn('>=13.0.0,<13.46.0|<12.77.0', 'v13.45.0'));
        $this->assertSame('12.77.0', ComposerVersions::fixedIn('>=13.0.0,<13.46.0|<12.77.0', 'v12.40.0'));
        $this->assertNull(ComposerVersions::fixedIn('>=1.0', '1.4.0'));
        $this->assertNull(ComposerVersions::fixedIn('<=1.4.0', '1.4.0'));
        $this->assertNull(ComposerVersions::fixedIn('<1.0.0', '2.0.0'));
        $this->assertSame('13.46.0', ComposerVersions::highest(['12.77.0', '13.46.0', '13.45.1']));
    }

    public function test_median_and_days(): void
    {
        $this->assertSame(3, ExposureCalculator::median([6, 2, 3, 5, 3]));
        $this->assertSame(4, ExposureCalculator::median([3, 5]));
        $this->assertNull(ExposureCalculator::median([]));
        $this->assertSame(366, ExposureCalculator::days('2028-01-01', '2029-01-01'));
        $this->assertSame(0, ExposureCalculator::days('2026-02-01', '2026-01-01'));
    }

    /**
     * @return array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}
     */
    private function interval(string $version, string $from, ?string $to, ?string $fromSha, ?string $toSha = null): array
    {
        return ['name' => 'acme/pkg', 'version' => $version, 'from' => $from, 'to' => $to, 'fromSha' => $fromSha, 'toSha' => $toSha];
    }

    private function advisory(string $constraint, string $published): Advisory
    {
        return new Advisory('PKSA-test', 'acme/pkg', 'Test', $published, 'high', null, null, null, $constraint);
    }

    /**
     * @param  list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>  $intervals
     * @return list<array<string, mixed>>
     */
    private function calculate(array $intervals, Advisory $advisory): array
    {
        return (new ExposureCalculator)->calculate(
            $intervals,
            ['acme/pkg' => [$advisory]],
            static fn (Advisory $advisory, string $version): bool => ComposerVersions::affects($advisory->affected, $version),
            '2026-01-01',
            '2026-12-15',
            self::START,
        );
    }
}
