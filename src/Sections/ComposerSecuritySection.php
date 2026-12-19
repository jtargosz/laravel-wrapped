<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Dependencies\ComposerConfig;
use Jtargosz\Wrapped\Dependencies\FileVersion;
use Jtargosz\Wrapped\Dependencies\LockHistory;
use Jtargosz\Wrapped\Dependencies\VersionTimeline;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Security\Advisory;
use Jtargosz\Wrapped\Security\ComposerVersions;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Security\PackagistAdvisories;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Known vulnerabilities in the Composer packages of the year: which were
 * patched and how fast, which are still open, and the settings in
 * composer.json and composer.lock that widen what Composer trusts.
 */
final class ComposerSecuritySection implements Section
{
    public const ID = 'composer-security';

    /** Source control systems; a package from one without a dist archive is built from a branch or tag. */
    private const VCS = ['git', 'hg', 'svn', 'fossil'];

    /**
     * Plugins that composer.json of laravel/laravel 10 to 13 allows. Every
     * new app has them, so they are not a choice worth reviewing.
     */
    private const SKELETON_PLUGINS = ['pestphp/pest-plugin', 'php-http/discovery'];

    public function __construct(
        private LockHistory $history,
        private PeriodRevisions $revisions,
        private PackagistAdvisories $packagist,
        private ExposureCalculator $exposures,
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

        $period = $context->period;
        $lock = $this->history->versions($repository, $period, 'composer.lock', DependenciesSection::composerState(...), 'composer-versions');
        $timeline = VersionTimeline::fromFileVersions($lock, static fn (mixed $state): array => is_array($state) ? $state : []);
        $signals = $this->signals(
            $this->history->versions($repository, $period, 'composer.json', static fn (string $content): ?array => ComposerConfig::parse($content), 'composer-config'),
            $this->history->versions($repository, $period, 'composer.lock', static fn (string $content): ?array => ComposerConfig::lockOrigins($content), 'composer-origins'),
        );

        $intervals = $timeline->intervals();

        if ($intervals === []) {
            // DependenciesSection already explains a missing composer.lock.
            return SectionResult::ok(self::ID, ['lockFound' => false, 'checked' => false, 'exposures' => [], 'summary' => self::summary([]), 'signals' => $signals]);
        }

        $packages = [];
        $branches = 0;

        foreach ($intervals as $interval) {
            if (ComposerVersions::comparable($interval['version']) === null) {
                $branches++;

                continue;
            }

            $packages[$interval['name']] = true;
        }

        $notes = new Notes;
        $lookup = $this->packagist->lookup(array_keys($packages), $context->offline);
        $exposures = $this->exposures->calculate(
            $intervals,
            $lookup->advisories,
            static fn (Advisory $advisory, string $version): bool => ComposerVersions::affects($advisory->affected, $version),
            $period->fromDate(),
            $period->toDate(),
            $this->revisions->start($repository, $period),
        );
        $exposures = $this->withFixes($exposures, $timeline->last());

        if ($lookup->unknown !== []) {
            $notes->add(Note::info(
                'packagist-unknown',
                sprintf(
                    '%d %s not on Packagist (private or from another repository), so %s not checked for advisories: %s.',
                    count($lookup->unknown),
                    count($lookup->unknown) === 1 ? 'package is' : 'packages are',
                    count($lookup->unknown) === 1 ? 'it was' : 'they were',
                    implode(', ', array_slice($lookup->unknown, 0, 5)).(count($lookup->unknown) > 5 ? ', …' : '')
                )
            ));
        }

        if ($branches > 0) {
            $notes->add(Note::info('composer-branches', sprintf('%d locked %s a branch such as dev-main; branches are not checked for advisories.', $branches, $branches === 1 ? 'version is' : 'versions are')));
        }

        if (! $lookup->complete()) {
            $notes->add(Note::warning(
                'packagist-unchecked',
                sprintf('%s %d of %d packages were not checked for advisories.', $lookup->error ?? 'Packagist did not answer.', count($lookup->unchecked), count($packages)),
                'Run php artisan wrapped --fresh when you are online.'
            ));
        }

        $data = [
            'lockFound' => true,
            'checked' => $lookup->complete(),
            'source' => 'packagist',
            'checkedAt' => $lookup->checkedAt,
            'fromCache' => $lookup->fromCache,
            'packages' => count($packages),
            'unknown' => $lookup->unknown,
            'unchecked' => count($lookup->unchecked),
            'exposures' => $exposures,
            'summary' => self::summary($exposures),
            'signals' => $signals,
        ];

        return $lookup->complete() ? SectionResult::ok(self::ID, $data, $notes) : SectionResult::partial(self::ID, $data, $notes);
    }

    /**
     * Counts of the latest exposure per package and advisory.
     *
     * @param  list<array<string, mixed>>  $exposures
     * @return array<string, mixed>
     */
    public static function summary(array $exposures): array
    {
        $counts = [ExposureCalculator::PATCHED => 0, ExposureCalculator::PATCHED_BEFORE => 0, ExposureCalculator::OPEN => 0];
        $severity = ['patched' => [], 'open' => []];
        $days = [];

        foreach (ExposureCalculator::latest($exposures) as $exposure) {
            $status = (string) $exposure['status'];
            $counts[$status]++;
            $group = $status === ExposureCalculator::OPEN ? 'open' : 'patched';
            $level = (string) ($exposure['advisory']['severity'] ?? 'unknown');
            $severity[$group][$level] = ($severity[$group][$level] ?? 0) + 1;

            if ($exposure['daysToPatch'] !== null) {
                $days[] = (int) $exposure['daysToPatch'];
            }
        }

        $order = static function (array $levels): array {
            $sorted = [];

            foreach ([...Advisory::SEVERITIES, 'unknown'] as $level) {
                if (isset($levels[$level])) {
                    $sorted[$level] = $levels[$level];
                }
            }

            return $sorted;
        };

        return [
            'patched' => $counts[ExposureCalculator::PATCHED] + $counts[ExposureCalculator::PATCHED_BEFORE],
            'patchedBefore' => $counts[ExposureCalculator::PATCHED_BEFORE],
            'open' => $counts[ExposureCalculator::OPEN],
            'medianDaysToPatch' => ExposureCalculator::median($days),
            'fastPatches' => count(array_filter($days, static fn (int $value): bool => $value <= 7)),
            'severity' => ['patched' => $order($severity['patched']), 'open' => $order($severity['open'])],
        ];
    }

    /**
     * Adds to each open exposure the version that fixes it, from the
     * advisory's range ("<13.46.0" is fixed in 13.46.0).
     *
     * @param  list<array<string, mixed>>  $exposures
     * @param  array<string, list<string>>  $locked  the lock at the end
     * @return list<array<string, mixed>>
     */
    private function withFixes(array $exposures, array $locked): array
    {
        foreach ($exposures as $index => $exposure) {
            $current = $locked[$exposure['package']][0] ?? null;
            $exposures[$index]['current'] = $current;
            $exposures[$index]['fixedIn'] = $exposure['status'] === ExposureCalculator::OPEN && $current !== null
                ? ComposerVersions::fixedIn((string) $exposure['advisory']['affected'], $current)
                : null;
        }

        return $exposures;
    }

    /**
     * Settings that let more code run or arrive unchecked.
     *
     * @param  list<FileVersion>  $config
     * @param  list<FileVersion>  $origins
     * @return list<array<string, mixed>>
     */
    private function signals(array $config, array $origins): array
    {
        $signals = [];
        $start = is_array($config[0]->state ?? null) ? $config[0]->state : null;
        $end = $config === [] ? null : $config[count($config) - 1]->state;

        if (is_array($end)) {
            $before = is_array($start['allowPlugins'] ?? null) ? $start['allowPlugins'] : [];

            if ($end['allowPlugins'] === true) {
                $signals[] = ['type' => 'plugins-all', 'date' => ($start['allowPlugins'] ?? null) === true ? null : $this->firstDate($config, static fn (array $state): bool => $state['allowPlugins'] === true)];
            } elseif (is_array($end['allowPlugins'])) {
                foreach ($end['allowPlugins'] as $plugin => $allowed) {
                    if ($allowed && ! ($before[$plugin] ?? false) && ($start['allowPlugins'] ?? null) !== true && ! in_array($plugin, self::SKELETON_PLUGINS, true)) {
                        $signals[] = ['type' => 'plugin', 'plugin' => (string) $plugin, 'date' => $this->firstDate($config, static fn (array $state): bool => is_array($state['allowPlugins']) && ($state['allowPlugins'][$plugin] ?? false))];
                    }
                }
            }

            if ($end['minimumStability'] === 'dev') {
                $signals[] = ['type' => 'minimum-stability', 'value' => 'dev', 'preferStable' => $end['preferStable']];
            }

            if (! $end['secureHttp']) {
                $signals[] = ['type' => 'secure-http'];
            }
        }

        $lock = $origins === [] ? null : $origins[count($origins) - 1]->state;

        foreach (is_array($lock) ? $lock : [] as $name => $package) {
            if ($package['dist'] === null && in_array($package['source'], self::VCS, true)) {
                $signals[] = ['type' => 'vcs-source', 'package' => (string) $name, 'source' => $package['source'], 'version' => $package['version']];
            }
        }

        return $signals;
    }

    /**
     * @param  list<FileVersion>  $versions
     * @param  callable(array<string, mixed>): bool  $matches
     */
    private function firstDate(array $versions, callable $matches): ?string
    {
        foreach ($versions as $version) {
            if (is_array($version->state) && $matches($version->state)) {
                return $version->atStart ? null : $version->date;
            }
        }

        return null;
    }
}
