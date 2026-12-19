<?php

namespace Jtargosz\Wrapped\Git;

use DateInterval;
use Jtargosz\Wrapped\Period\Period;

/**
 * The commits that frame a period on the main line (first parents):
 * the last one before it starts and the last one before it ends.
 */
final class PeriodRevisions
{
    /** The tree of a repository without files. */
    public const EMPTY_TREE = '4b825dc642cb6eb9a060e54bf8d69288fbee4904';

    /** @var array<string, string|null> */
    private array $cache = [];

    public function __construct(private Git $git) {}

    /**
     * The last main-line commit before the period, or null when the history
     * starts inside the period.
     */
    public function start(RepositoryInfo $repository, Period $period): ?string
    {
        return $this->lastBefore($repository, $period->fromDate());
    }

    /**
     * The last main-line commit of the period: HEAD for a period that runs
     * to today, otherwise the last commit before the day after it ends.
     */
    public function end(RepositoryInfo $repository, Period $period, string $today): ?string
    {
        if ($period->toDate() >= $today) {
            return $repository->head;
        }

        return $this->lastBefore($repository, $period->to->add(new DateInterval('P1D'))->format('Y-m-d'));
    }

    private function lastBefore(RepositoryInfo $repository, string $day): ?string
    {
        if ($repository->head === null) {
            return null;
        }

        $key = $repository->head.'@'.$day;

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        // Committer dates, in UTC, so every machine finds the same commit.
        $result = $this->git->run($repository->directory, [
            'rev-list', '-1', '--first-parent', '--before='.$day.' 00:00:00 +0000', $repository->head,
        ]);

        $sha = $result->successful() ? $result->trimmed() : '';

        return $this->cache[$key] = $sha !== '' ? $sha : null;
    }
}
