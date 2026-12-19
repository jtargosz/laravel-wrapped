<?php

namespace Jtargosz\Wrapped\Dependencies;

use DateInterval;
use DateTimeImmutable;
use Jtargosz\Wrapped\Git\BlobReader;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Period\Period;

/**
 * The versions of one file during a period, on the main line: what the
 * team shipped, with the date it landed there (a merge, not the day the
 * branch commit was written).
 */
final class LockHistory
{
    /** @var array<string, list<FileVersion>> */
    private array $cache = [];

    public function __construct(
        private Git $git,
        private PeriodRevisions $revisions,
        private BlobReader $blobs,
    ) {}

    /**
     * @param  string  $file  path inside the app folder, e.g. "composer.lock"
     * @param  callable(string): mixed  $parse  turns the content into a compact state
     * @param  string  $cacheKey  the parser's name, so different parsers do not share results
     * @return list<FileVersion> oldest first, starting with the state at the period start
     */
    public function versions(RepositoryInfo $repository, Period $period, string $file, callable $parse, string $cacheKey): array
    {
        if ($repository->head === null) {
            return [];
        }

        $key = implode('|', [$repository->directory, $repository->head, $period->key(), $period->toDate(), $file, $cacheKey]);

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $path = $repository->prefix.$file;
        $start = $this->revisions->start($repository, $period);
        $changes = $this->changes($repository, $period, $file);

        $names = [];
        $entries = [];

        if ($start !== null) {
            $names[] = $start.':'.$path;
        }

        $entries[] = ['sha' => $start, 'date' => $period->fromDate(), 'name' => $start !== null ? $start.':'.$path : null, 'start' => true];

        foreach ($changes as $change) {
            $names[] = $change['sha'].':'.$path;
            $entries[] = ['sha' => $change['sha'], 'date' => $change['date'], 'name' => $change['sha'].':'.$path, 'start' => false];
        }

        $states = [];
        $this->blobs->each($repository, $names, static function (string $name, ?string $content) use (&$states, $parse): void {
            $states[$name] = $content === null ? null : $parse($content);
        });

        $versions = [];

        foreach ($entries as $entry) {
            $versions[] = new FileVersion(
                $entry['sha'],
                $entry['date'],
                $entry['name'] !== null ? ($states[$entry['name']] ?? null) : null,
                $entry['start'],
            );
        }

        return $this->cache[$key] = $versions;
    }

    /**
     * Main-line commits that changed the file during the period, oldest first.
     *
     * @return list<array{sha: string, date: string}>
     */
    private function changes(RepositoryInfo $repository, Period $period, string $file): array
    {
        $since = $period->from->sub(new DateInterval('P1D'))->format('Y-m-d');
        $until = $period->to->add(new DateInterval('P2D'))->format('Y-m-d');

        $result = $this->git->run($repository->directory, [
            'log', '--first-parent', '--reverse', '--format=%H%x1f%cI',
            '--since='.$since.' 00:00:00 +0000', '--until='.$until.' 00:00:00 +0000',
            $repository->head, '--', $file,
        ]);

        if (! $result->successful()) {
            return [];
        }

        $changes = [];

        foreach (preg_split('/\R/', $result->trimmed()) ?: [] as $line) {
            $parts = explode("\x1f", $line);

            if (count($parts) !== 2) {
                continue;
            }

            $date = DateTimeImmutable::createFromFormat(DATE_ATOM, trim($parts[1]));

            if ($date !== false && $period->contains($date->format('Y-m-d'))) {
                $changes[] = ['sha' => $parts[0], 'date' => $date->format('Y-m-d')];
            }
        }

        return $changes;
    }
}
