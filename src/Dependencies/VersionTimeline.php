<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * Package versions over the states of a lock file: what changed, when,
 * and how long each version stayed.
 */
final class VersionTimeline
{
    /**
     * @param  list<array{date: string, sha: string|null, versions: array<string, list<string>>}>  $states  oldest first
     */
    public function __construct(private array $states) {}

    /**
     * @param  list<FileVersion>  $versions
     * @param  callable(mixed): array<string, list<string>>  $versionsOf  package => versions, from a parsed state
     */
    public static function fromFileVersions(array $versions, callable $versionsOf): self
    {
        $states = [];

        foreach ($versions as $version) {
            $states[] = [
                'date' => $version->date,
                'sha' => $version->sha,
                'versions' => $version->state === null ? [] : $versionsOf($version->state),
            ];
        }

        return new self($states);
    }

    /**
     * @return array<string, list<string>>
     */
    public function first(): array
    {
        return $this->states[0]['versions'] ?? [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function last(): array
    {
        return $this->states === [] ? [] : $this->states[count($this->states) - 1]['versions'];
    }

    /**
     * Changes of a package's main version (its first, top-level one).
     *
     * @return list<array{date: string, sha: string|null, from: string|null, to: string|null}>
     */
    public function changes(string $name): array
    {
        $changes = [];
        $previous = null;

        foreach ($this->states as $index => $state) {
            $current = $state['versions'][$name][0] ?? null;

            if ($index > 0 && $current !== $previous) {
                $changes[] = ['date' => $state['date'], 'sha' => $state['sha'], 'from' => $previous, 'to' => $current];
            }

            $previous = $current;
        }

        return $changes;
    }

    /**
     * How long each package version was present: from the state that
     * brought it to the state that removed it (null: still there at the end).
     *
     * @return list<array{name: string, version: string, from: string, to: string|null, fromSha: string|null, toSha: string|null}>
     */
    public function intervals(): array
    {
        $open = [];
        $closed = [];

        foreach ($this->states as $state) {
            $present = [];

            foreach ($state['versions'] as $name => $versions) {
                foreach ($versions as $version) {
                    $present[$name."\0".$version] = [$name, $version];
                }
            }

            foreach ($open as $key => $interval) {
                if (! isset($present[$key])) {
                    $interval['to'] = $state['date'];
                    $interval['toSha'] = $state['sha'];
                    $closed[] = $interval;
                    unset($open[$key]);
                }
            }

            foreach ($present as $key => [$name, $version]) {
                $open[$key] ??= [
                    'name' => $name,
                    'version' => $version,
                    'from' => $state['date'],
                    'to' => null,
                    'fromSha' => $state['sha'],
                    'toSha' => null,
                ];
            }
        }

        $intervals = array_merge($closed, array_values($open));
        usort($intervals, static fn (array $a, array $b): int => [$a['name'], $a['from'], $a['version']] <=> [$b['name'], $b['from'], $b['version']]);

        return $intervals;
    }

    /**
     * The number of lock file versions inside the period.
     */
    public function updates(): int
    {
        return max(0, count($this->states) - 1);
    }
}
