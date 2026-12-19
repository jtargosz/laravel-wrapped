<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Dependencies\ComposerLock;
use Jtargosz\Wrapped\Dependencies\FileVersion;
use Jtargosz\Wrapped\Dependencies\LockedPackage;
use Jtargosz\Wrapped\Dependencies\LockHistory;
use Jtargosz\Wrapped\Dependencies\Manifest;
use Jtargosz\Wrapped\Dependencies\NpmLock;
use Jtargosz\Wrapped\Dependencies\Version;
use Jtargosz\Wrapped\Dependencies\VersionTimeline;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * The year of composer.lock and package-lock.json: Laravel upgrades, major
 * versions of direct dependencies, packages added and removed.
 */
final class DependenciesSection implements Section
{
    public const ID = 'dependencies';

    private const FRAMEWORK = 'laravel/framework';

    private const OTHER_JS_LOCKS = ['yarn.lock', 'pnpm-lock.yaml', 'bun.lock', 'bun.lockb'];

    public function __construct(
        private LockHistory $history,
        private PeriodRevisions $revisions,
        private Git $git,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function run(SectionContext $context): SectionResult
    {
        $repository = $context->repository;

        if (! $repository->hasHistory()) {
            return SectionResult::skipped(self::ID, Note::info('no-history', 'There is no Git history to read.'));
        }

        $notes = new Notes;
        $period = $context->period;

        $composer = $this->ecosystem(
            $this->history->versions($repository, $period, 'composer.lock', self::composerState(...), 'composer-versions'),
            $this->history->versions($repository, $period, 'composer.json', static fn (string $content): ?array => Manifest::composer($content), 'composer-manifest'),
        );

        $npm = $this->ecosystem(
            $this->history->versions($repository, $period, 'package-lock.json', self::npmState(...), 'npm-versions'),
            $this->history->versions($repository, $period, 'package.json', static fn (string $content): ?array => Manifest::npm($content), 'npm-manifest'),
        );

        if (! $composer['lockFound']) {
            $notes->add(Note::info(
                'no-composer-lock',
                'composer.lock is not committed, so Laravel upgrades and package changes are not shown.'
            ));
        }

        if ($npm['manifestFound'] && ! $npm['lockFound']) {
            $other = $this->otherJavaScriptLocks($repository, $context);

            $notes->add(Note::info(
                'no-npm-lock',
                $other !== []
                    ? sprintf('JavaScript packages are locked with %s, which Wrapped does not read yet; only package-lock.json is supported.', implode(', ', $other))
                    : 'package.json has no committed package-lock.json, so JavaScript package changes are not shown.'
            ));
        }

        $composerJson = $this->lastState($this->history->versions($repository, $period, 'composer.json', static fn (string $content): ?array => Manifest::composer($content), 'composer-manifest'));

        return SectionResult::ok(self::ID, [
            'laravel' => $this->laravel($composer['timeline']),
            'php' => [
                'constraint' => is_array($composerJson) ? $composerJson['php'] : null,
                'platform' => is_array($composerJson) ? $composerJson['platformPhp'] : null,
            ],
            'composer' => $composer['summary'],
            'npm' => $npm['summary'],
        ], $notes);
    }

    /**
     * @return array<string, list<string>>|null
     */
    public static function composerState(string $content): ?array
    {
        $packages = ComposerLock::parse($content);

        if ($packages === null) {
            return null;
        }

        return array_map(static fn (LockedPackage $package): array => [$package->version], $packages);
    }

    /**
     * Top-level versions only: the ones the app itself loads.
     *
     * @return array<string, list<string>>|null
     */
    public static function npmState(string $content): ?array
    {
        $packages = NpmLock::parse($content);

        if ($packages === null) {
            return null;
        }

        return array_map(static fn (LockedPackage $package): array => [$package->version], NpmLock::topLevel($packages));
    }

    /**
     * @param  list<FileVersion>  $lock
     * @param  list<FileVersion>  $manifest
     * @return array{lockFound: bool, manifestFound: bool, timeline: VersionTimeline, summary: array<string, mixed>}
     */
    private function ecosystem(array $lock, array $manifest): array
    {
        $timeline = VersionTimeline::fromFileVersions($lock, static fn (mixed $state): array => is_array($state) ? $state : []);
        $lockFound = $this->lastState($lock) !== null;
        $start = $this->directPackages($manifest[0] ?? null);
        $endState = $manifest === [] ? null : $manifest[count($manifest) - 1];
        $end = $this->directPackages($endState);

        $added = [];
        $removed = [];

        foreach (array_diff_key($end, $start) as $name => $info) {
            $added[] = ['package' => (string) $name, 'dev' => $info['dev'], 'date' => $this->firstSeen($manifest, (string) $name)];
        }

        foreach (array_diff_key($start, $end) as $name => $info) {
            $removed[] = ['package' => (string) $name, 'dev' => $info['dev'], 'date' => $this->firstGone($manifest, (string) $name)];
        }

        $majors = [];
        $direct = array_keys($end + $start);

        if (! in_array(self::FRAMEWORK, $direct, true) && isset($timeline->last()[self::FRAMEWORK])) {
            $direct[] = self::FRAMEWORK;
        }

        foreach ($direct as $name) {
            foreach ($timeline->changes((string) $name) as $change) {
                if ($change['from'] !== null && $change['to'] !== null && Version::isMajorUpgrade($change['from'], $change['to'])) {
                    // An upgrade that was reverted and made again is one upgrade, on its first date.
                    $majors[$name."\0".Version::pretty($change['from'])."\0".Version::pretty($change['to'])] ??= [
                        'package' => (string) $name,
                        'from' => Version::pretty($change['from']),
                        'to' => Version::pretty($change['to']),
                        'date' => $change['date'],
                    ];
                }
            }
        }

        $majors = array_values($majors);
        usort($majors, static fn (array $a, array $b): int => [$a['date'], $a['package']] <=> [$b['date'], $b['package']]);
        usort($added, static fn (array $a, array $b): int => [(string) $a['date'], $a['package']] <=> [(string) $b['date'], $b['package']]);
        usort($removed, static fn (array $a, array $b): int => [(string) $a['date'], $a['package']] <=> [(string) $b['date'], $b['package']]);

        return [
            'lockFound' => $lockFound,
            'manifestFound' => $endState?->state !== null,
            'timeline' => $timeline,
            'summary' => [
                'lockFound' => $lockFound,
                'updates' => $timeline->updates(),
                'packages' => ['start' => count($timeline->first()), 'end' => count($timeline->last())],
                'direct' => ['start' => count($start), 'end' => count($end)],
                'added' => $added,
                'removed' => $removed,
                'majorUpgrades' => $majors,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function laravel(VersionTimeline $timeline): ?array
    {
        $start = $timeline->first()[self::FRAMEWORK][0] ?? null;
        $end = $timeline->last()[self::FRAMEWORK][0] ?? null;

        if ($start === null && $end === null) {
            return null;
        }

        $changes = $timeline->changes(self::FRAMEWORK);
        $majors = [];

        foreach ($changes as $change) {
            if ($change['from'] !== null && $change['to'] !== null && Version::isMajorUpgrade($change['from'], $change['to'])) {
                $majors[Version::major($change['from']).'-'.Version::major($change['to'])] ??= [
                    'from' => Version::major($change['from']),
                    'to' => Version::major($change['to']),
                    'fromVersion' => Version::pretty($change['from']),
                    'toVersion' => Version::pretty($change['to']),
                    'date' => $change['date'],
                ];
            }
        }

        return [
            'start' => $start !== null ? Version::pretty($start) : null,
            'end' => $end !== null ? Version::pretty($end) : null,
            'updates' => count($changes),
            'majorUpgrades' => array_values($majors),
        ];
    }

    /**
     * @return array<string, array{constraint: string, dev: bool}>
     */
    private function directPackages(?FileVersion $version): array
    {
        $state = $version?->state;

        return is_array($state) && is_array($state['packages'] ?? null) ? $state['packages'] : [];
    }

    /**
     * @param  list<FileVersion>  $versions
     */
    private function firstSeen(array $versions, string $name): ?string
    {
        foreach ($versions as $version) {
            if (isset($this->directPackages($version)[$name])) {
                return $version->atStart ? null : $version->date;
            }
        }

        return null;
    }

    /**
     * @param  list<FileVersion>  $versions
     */
    private function firstGone(array $versions, string $name): ?string
    {
        $seen = false;

        foreach ($versions as $version) {
            $present = isset($this->directPackages($version)[$name]);

            if ($seen && ! $present) {
                return $version->date;
            }

            $seen = $seen || $present;
        }

        return null;
    }

    /**
     * @param  list<FileVersion>  $versions
     */
    private function lastState(array $versions): mixed
    {
        return $versions === [] ? null : $versions[count($versions) - 1]->state;
    }

    /**
     * @return list<string>
     */
    private function otherJavaScriptLocks(RepositoryInfo $repository, SectionContext $context): array
    {
        $end = $this->revisions->end($repository, $context->period, $context->clock->now()->format('Y-m-d')) ?? $repository->head;

        if ($end === null) {
            return [];
        }

        $result = $this->git->run($repository->directory, ['ls-tree', '--name-only', $end, '--', ...self::OTHER_JS_LOCKS]);

        if (! $result->successful() || $result->trimmed() === '') {
            return [];
        }

        return array_map(static fn (string $path): string => basename($path), preg_split('/\R/', $result->trimmed()) ?: []);
    }
}
