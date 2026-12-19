<?php

namespace Jtargosz\Wrapped\Security;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a project had a vulnerable package version, for Composer and npm.
 *
 * - The lock history gives the time each package version was present.
 * - Back-to-back vulnerable versions of a package make one exposure, so
 *   13.44.0 then 13.45.0 is one exposure to an advisory that hits both.
 * - Time to patch runs from the later of publication and the exposure's
 *   start to its end.
 * - An exposure that ended before the advisory was published was patched
 *   ahead of it; one without an end is still open.
 */
final class ExposureCalculator
{
    public const PATCHED = 'patched';

    public const PATCHED_BEFORE = 'patched-before';

    public const OPEN = 'open';

    /**
     * @param  list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>  $intervals  VersionTimeline::intervals()
     * @param  array<string, list<Advisory>>  $advisories  package => its advisories
     * @param  callable(Advisory, string): bool  $affects  whether an advisory hits a version
     * @param  string  $periodFrom  Y-m-d
     * @param  string  $periodTo  Y-m-d, the end for open exposures
     * @param  string|null  $startSha  the revision of the period start, to tell versions that were already there
     * @return list<array<string, mixed>> oldest first
     */
    public function calculate(array $intervals, array $advisories, callable $affects, string $periodFrom, string $periodTo, ?string $startSha): array
    {
        $byPackage = [];

        foreach ($intervals as $interval) {
            $byPackage[$interval['name']][] = $interval;
        }

        $exposures = [];

        foreach ($advisories as $package => $list) {
            $present = $byPackage[$package] ?? [];

            if ($present === []) {
                continue;
            }

            usort($present, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);

            foreach ($list as $advisory) {
                $affected = array_values(array_filter($present, static fn (array $interval): bool => $affects($advisory, $interval['version'])));

                foreach ($this->merge($affected) as $run) {
                    $exposures[] = $this->exposure($advisory, $run, $present, $periodFrom, $periodTo, $startSha);
                }
            }
        }

        usort($exposures, static fn (array $a, array $b): int => [$a['start'], $a['package'], $a['advisory']['id']] <=> [$b['start'], $b['package'], $b['advisory']['id']]);

        return $exposures;
    }

    /**
     * The last exposure of each package and advisory: an advisory that was
     * patched and came back is open, one patched twice counts once.
     *
     * @param  list<array<string, mixed>>  $exposures
     * @return list<array<string, mixed>>
     */
    public static function latest(array $exposures): array
    {
        $latest = [];

        foreach ($exposures as $exposure) {
            $latest[$exposure['package']."\0".$exposure['advisory']['id']] = $exposure;
        }

        return array_values($latest);
    }

    /**
     * Groups intervals that follow each other: one ends in the lock
     * version where the next begins.
     *
     * @param  list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>  $intervals
     * @return list<list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>>
     */
    private function merge(array $intervals): array
    {
        $runs = [];
        $current = [];

        foreach ($intervals as $interval) {
            $last = $current === [] ? null : $current[count($current) - 1];

            if ($last !== null && ($last['to'] === null || $this->follows($last, $interval))) {
                $current[] = $interval;

                continue;
            }

            if ($current !== []) {
                $runs[] = $current;
            }

            $current = [$interval];
        }

        if ($current !== []) {
            $runs[] = $current;
        }

        return $runs;
    }

    /**
     * @param  array{to: string|null, toSha: string|null}  $earlier
     * @param  array{from: string, fromSha: string|null}  $later
     */
    private function follows(array $earlier, array $later): bool
    {
        if ($earlier['toSha'] !== null || $later['fromSha'] !== null) {
            return $earlier['toSha'] === $later['fromSha'];
        }

        return $earlier['to'] === $later['from'];
    }

    /**
     * @param  list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>  $run
     * @param  list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>  $present  every version of the package
     * @return array<string, mixed>
     */
    private function exposure(Advisory $advisory, array $run, array $present, string $periodFrom, string $periodTo, ?string $startSha): array
    {
        $first = $run[0];
        $last = $run[count($run) - 1];
        $start = $first['from'];
        $end = $last['to'];
        $next = null;

        if ($end !== null) {
            foreach ($present as $interval) {
                if ($interval['fromSha'] !== null && $interval['fromSha'] === $last['toSha']) {
                    $next = $interval['version'];
                }
            }
        }

        $published = $advisory->published;
        $from = $published !== null && $published > $start ? $published : $start;

        if ($end === null) {
            $status = self::OPEN;
        } elseif ($published !== null && $end < $published) {
            $status = self::PATCHED_BEFORE;
        } else {
            $status = self::PATCHED;
        }

        return [
            'package' => $advisory->package,
            'advisory' => $advisory->toArray(),
            'versions' => array_values(array_unique(array_column($run, 'version'))),
            'start' => $start,
            // Present before the period: the exposure may have begun earlier.
            'startedBefore' => $start === $periodFrom && $first['fromSha'] !== null && $first['fromSha'] === $startSha,
            'end' => $end,
            'endSha' => $last['toSha'],
            'endedBy' => $end === null ? null : ($next !== null ? 'update' : 'removal'),
            'endVersion' => $next,
            'status' => $status,
            'daysToPatch' => $status === self::PATCHED && $published !== null ? self::days($from, (string) $end) : null,
            'daysAhead' => $status === self::PATCHED_BEFORE ? self::days((string) $end, (string) $published) : null,
            'daysOpen' => $status === self::OPEN ? self::days($from > $periodTo ? $periodTo : $from, $periodTo) : null,
        ];
    }

    public static function days(string $from, string $to): int
    {
        $utc = new DateTimeZone('UTC');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $utc);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $utc);

        if ($start === false || $end === false || $end < $start) {
            return 0;
        }

        return (int) $start->diff($end)->days;
    }

    /**
     * The median of whole days, rounded down to a day.
     *
     * @param  list<int>  $values
     */
    public static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : intdiv($values[$middle - 1] + $values[$middle], 2);
    }
}
