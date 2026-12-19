<?php

namespace Jtargosz\Wrapped\Sections;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Jtargosz\Wrapped\Git\Automation;
use Jtargosz\Wrapped\Git\Commit;

/**
 * Counters filled commit by commit, so the log is read once and not kept.
 */
final class ActivityStats
{
    /** Commits from midnight to 04:59 on the author's clock count as night work. */
    public const NIGHT_UNTIL_HOUR = 5;

    private int $commits = 0;

    /** @var array<string, int> */
    private array $days = [];

    /** @var array<string, int> */
    private array $months = [];

    /** @var array<int, list<int>> weekday 1-7 (Monday first) => 24 hourly counts */
    private array $heatmap = [];

    private int $nights = 0;

    private int $weekends = 0;

    private int $added = 0;

    private int $deleted = 0;

    /** @var array<string, array{name: string, commits: int, lines: int}> */
    private array $people = [];

    /** @var array<string, int> */
    private array $files = [];

    /** @var array{sha: string, subject: string, date: string, lines: int, files: int}|null */
    private ?array $biggest = null;

    private int $aiCommits = 0;

    /** @var array<string, int> */
    private array $agents = [];

    /** @var array<string, int> */
    private array $bots = [];

    private int $dependencyCommits = 0;

    /** @var array{sha: string, date: string}|null */
    private ?array $first = null;

    /** @var array{sha: string, date: string}|null */
    private ?array $last = null;

    public function __construct(string $from, string $to)
    {
        foreach ($this->monthsBetween($from, $to) as $month) {
            $this->months[$month] = 0;
        }

        for ($day = 1; $day <= 7; $day++) {
            $this->heatmap[$day] = array_fill(0, 24, 0);
        }
    }

    /**
     * @param  array{kind: string, name: string}|null  $author  null for a person
     * @param  list<string>  $agents  AI agents among the author and co-authors
     */
    public function add(Commit $commit, ?array $author, array $agents): void
    {
        // Bots work every day of the week; their commits would make every
        // team look like weekend warriors. They are counted on their own.
        if ($author !== null && $author['kind'] !== Automation::AI_AGENT) {
            $this->bots[$author['name']] = ($this->bots[$author['name']] ?? 0) + 1;

            if ($author['kind'] === Automation::DEPENDENCY_BOT) {
                $this->dependencyCommits++;
            }

            return;
        }

        $date = $commit->localDate();
        $this->commits++;
        $this->days[$date] = ($this->days[$date] ?? 0) + 1;
        $month = substr($date, 0, 7);
        $this->months[$month] = ($this->months[$month] ?? 0) + 1;

        $weekday = (int) $commit->authoredAt->format('N');
        $hour = (int) $commit->authoredAt->format('G');
        $this->heatmap[$weekday][$hour]++;

        if ($hour < self::NIGHT_UNTIL_HOUR) {
            $this->nights++;
        }

        if ($weekday >= 6) {
            $this->weekends++;
        }

        $lines = 0;
        $changedFiles = 0;

        foreach ($commit->files as $file) {
            if (GeneratedFiles::matches($file['path'])) {
                continue;
            }

            $changedFiles++;
            $this->files[$file['path']] = ($this->files[$file['path']] ?? 0) + 1;
            $lines += (int) $file['added'] + (int) $file['deleted'];
            $this->added += (int) $file['added'];
            $this->deleted += (int) $file['deleted'];
        }

        if ($changedFiles > 0 && ($this->biggest === null || $lines > $this->biggest['lines'])) {
            $this->biggest = [
                'sha' => $commit->sha,
                'subject' => $commit->subject,
                'date' => $date,
                'lines' => $lines,
                'files' => $changedFiles,
            ];
        }

        if ($agents !== []) {
            $this->aiCommits++;

            foreach ($agents as $agent) {
                $this->agents[$agent] = ($this->agents[$agent] ?? 0) + 1;
            }
        }

        if ($author === null) {
            $key = $commit->authorEmail !== '' ? $commit->authorEmail : strtolower($commit->authorName);
            $this->people[$key] ??= ['name' => $commit->authorName, 'commits' => 0, 'lines' => 0];
            $this->people[$key]['commits']++;
            $this->people[$key]['lines'] += $lines;
        }

        // The log is newest first.
        $this->last ??= ['sha' => $commit->sha, 'date' => $date];
        $this->first = ['sha' => $commit->sha, 'date' => $date];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(int $topFiles, int $topPeople): array
    {
        $activeDays = array_keys($this->days);
        sort($activeDays);

        $files = [];
        $paths = $this->files;
        uksort($paths, fn (string $a, string $b): int => [$this->files[$b], $a] <=> [$this->files[$a], $b]);

        foreach (array_slice($paths, 0, $topFiles, true) as $path => $count) {
            $files[] = ['path' => (string) $path, 'commits' => $count];
        }

        $people = array_values($this->people);
        usort($people, static fn (array $a, array $b): int => [$b['commits'], $a['name']] <=> [$a['commits'], $b['name']]);

        arsort($this->agents);
        arsort($this->bots);

        return [
            // Commits by people and AI agents; bot commits are in "bots".
            'commits' => $this->commits,
            'allCommits' => $this->commits + array_sum($this->bots),
            'activeDays' => count($activeDays),
            'people' => count($this->people),
            'peopleList' => array_slice($people, 0, $topPeople),
            'lines' => ['added' => $this->added, 'deleted' => $this->deleted],
            'months' => $this->months,
            'busiestMonth' => $this->busiestMonth(),
            'busiestDay' => $this->busiestDay(),
            'heatmap' => array_values($this->heatmap),
            'busiestHour' => $this->busiestHour(),
            'nights' => $this->nights,
            'weekends' => $this->weekends,
            'streak' => $this->streak($activeDays),
            'longestBreak' => $this->longestBreak($activeDays),
            'biggestCommit' => $this->biggest,
            'topFiles' => $files,
            'ai' => [
                'commits' => $this->aiCommits,
                'share' => $this->commits > 0 ? round($this->aiCommits / $this->commits, 4) : 0.0,
                'agents' => $this->agents,
            ],
            'bots' => [
                'commits' => array_sum($this->bots),
                'dependencyCommits' => $this->dependencyCommits,
                'byName' => $this->bots,
            ],
            'firstCommit' => $this->first,
            'lastCommit' => $this->last,
        ];
    }

    /**
     * @return array{month: string, commits: int}|null
     */
    private function busiestMonth(): ?array
    {
        $best = null;

        foreach ($this->months as $month => $count) {
            if ($count > 0 && ($best === null || $count > $best['commits'])) {
                $best = ['month' => (string) $month, 'commits' => $count];
            }
        }

        return $best;
    }

    /**
     * @return array{date: string, commits: int}|null
     */
    private function busiestDay(): ?array
    {
        $best = null;
        $days = $this->days;
        ksort($days);

        foreach ($days as $day => $count) {
            if ($best === null || $count > $best['commits']) {
                $best = ['date' => (string) $day, 'commits' => $count];
            }
        }

        return $best;
    }

    /**
     * @return array{weekday: int, hour: int, commits: int}|null
     */
    private function busiestHour(): ?array
    {
        $best = null;

        foreach ($this->heatmap as $weekday => $hours) {
            foreach ($hours as $hour => $count) {
                if ($count > 0 && ($best === null || $count > $best['commits'])) {
                    $best = ['weekday' => $weekday, 'hour' => $hour, 'commits' => $count];
                }
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $days  sorted Y-m-d
     * @return array{days: int, from: string, to: string}|null
     */
    private function streak(array $days): ?array
    {
        $best = null;
        $start = null;
        $previous = null;

        foreach ($days as $day) {
            if ($previous === null || $this->daysBetween($previous, $day) !== 1) {
                $start = $day;
            }

            $length = $this->daysBetween((string) $start, $day) + 1;

            if ($best === null || $length > $best['days']) {
                $best = ['days' => $length, 'from' => (string) $start, 'to' => $day];
            }

            $previous = $day;
        }

        return $best;
    }

    /**
     * The longest run of days without a commit between two active days.
     *
     * @param  list<string>  $days  sorted Y-m-d
     * @return array{days: int, from: string, to: string}|null
     */
    private function longestBreak(array $days): ?array
    {
        $best = null;

        for ($i = 1, $count = count($days); $i < $count; $i++) {
            $gap = $this->daysBetween($days[$i - 1], $days[$i]) - 1;

            if ($gap > 0 && ($best === null || $gap > $best['days'])) {
                $best = [
                    'days' => $gap,
                    'from' => $this->shift($days[$i - 1], 1),
                    'to' => $this->shift($days[$i], -1),
                ];
            }
        }

        return $best;
    }

    private function daysBetween(string $from, string $to): int
    {
        return (int) $this->date($from)->diff($this->date($to))->format('%r%a');
    }

    private function shift(string $day, int $days): string
    {
        $date = $this->date($day);
        $interval = new DateInterval('P'.abs($days).'D');

        return ($days >= 0 ? $date->add($interval) : $date->sub($interval))->format('Y-m-d');
    }

    /**
     * @return list<string>
     */
    private function monthsBetween(string $from, string $to): array
    {
        $months = [];
        $cursor = $this->date(substr($from, 0, 7).'-01');
        $end = substr($to, 0, 7);

        while ($cursor->format('Y-m') <= $end) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->add(new DateInterval('P1M'));
        }

        return $months;
    }

    private function date(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day.' 00:00:00', new DateTimeZone('UTC'));
    }
}
