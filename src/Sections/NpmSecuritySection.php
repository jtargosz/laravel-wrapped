<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Dependencies\FileVersion;
use Jtargosz\Wrapped\Dependencies\LockedPackage;
use Jtargosz\Wrapped\Dependencies\LockHistory;
use Jtargosz\Wrapped\Dependencies\NpmLock;
use Jtargosz\Wrapped\Dependencies\VersionTimeline;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Security\Advisory;
use Jtargosz\Wrapped\Security\ComposerVersions;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Security\OsvClient;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Known vulnerabilities and malicious versions in every package of
 * package-lock.json during the period (nested ones too: they run as well),
 * from OSV.dev, and the lock entries that widen what npm trusts.
 */
final class NpmSecuritySection implements Section
{
    public const ID = 'npm-security';

    /** Hosts that serve the public npm registry. */
    private const REGISTRIES = ['registry.npmjs.org', 'registry.yarnpkg.com'];

    public function __construct(
        private LockHistory $history,
        private PeriodRevisions $revisions,
        private OsvClient $osv,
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
        $timeline = VersionTimeline::fromFileVersions(
            $this->history->versions($repository, $period, 'package-lock.json', self::versionsState(...), 'npm-all-versions'),
            static fn (mixed $state): array => is_array($state) ? $state : [],
        );
        $intervals = $timeline->intervals();

        if ($intervals === []) {
            // DependenciesSection explains a missing package-lock.json and other lock files.
            return SectionResult::ok(self::ID, ['lockFound' => false, 'checked' => false, 'exposures' => [], 'malicious' => [], 'summary' => self::summary([], 0), 'signals' => []]);
        }

        $signals = $this->signals($this->history->versions($repository, $period, 'package-lock.json', self::originsState(...), 'npm-origins'));
        $pairs = [];

        foreach ($intervals as $interval) {
            $pairs[$interval['name']][] = $interval['version'];
        }

        $versions = array_sum(array_map(static fn (array $list): int => count(array_unique($list)), $pairs));
        $lookup = $this->osv->lookup($pairs, 'npm', $context->offline);
        $exposures = $this->exposures->calculate(
            $intervals,
            $lookup->advisories,
            static fn (Advisory $advisory, string $version): bool => in_array($version, $advisory->versions, true),
            $period->fromDate(),
            $period->toDate(),
            $this->revisions->start($repository, $period),
        );
        $last = $timeline->last();

        foreach ($exposures as $index => $exposure) {
            $current = $last[$exposure['package']] ?? [];
            $vulnerable = array_values(array_intersect($current, (array) $exposure['versions']));
            $exposures[$index]['current'] = $vulnerable[0] ?? ($current[0] ?? null);
            $exposures[$index]['fixedIn'] = $exposure['status'] === ExposureCalculator::OPEN && $vulnerable !== []
                ? ComposerVersions::fixedIn((string) $exposure['advisory']['affected'], $vulnerable[0])
                : null;
        }

        $malicious = array_values(array_filter($exposures, static fn (array $exposure): bool => (bool) $exposure['advisory']['malicious']));
        $exposures = array_values(array_filter($exposures, static fn (array $exposure): bool => ! $exposure['advisory']['malicious']));
        $notes = new Notes;

        if (! $lookup->complete()) {
            $notes->add(Note::warning(
                'osv-unchecked',
                sprintf('%s %d of %d npm versions were not checked.', $lookup->error ?? 'OSV.dev did not answer.', count($lookup->unchecked), $versions),
                'Run php artisan wrapped --fresh when you are online.'
            ));
        } elseif ($lookup->error !== null) {
            $notes->add(Note::warning('osv-details', $lookup->error, 'Run php artisan wrapped --fresh to try again.'));
        }

        $data = [
            'lockFound' => true,
            'checked' => $lookup->complete(),
            'source' => 'osv',
            'checkedAt' => $lookup->checkedAt,
            'fromCache' => $lookup->fromCache,
            'versions' => $versions,
            'unchecked' => count($lookup->unchecked),
            'exposures' => $exposures,
            'malicious' => $malicious,
            'summary' => self::summary($exposures, count(ExposureCalculator::latest($malicious))),
            'signals' => $signals,
        ];

        return $lookup->complete() ? SectionResult::ok(self::ID, $data, $notes) : SectionResult::partial(self::ID, $data, $notes);
    }

    /**
     * @param  list<array<string, mixed>>  $exposures
     * @return array<string, mixed>
     */
    public static function summary(array $exposures, int $malicious): array
    {
        return ComposerSecuritySection::summary($exposures) + ['malicious' => $malicious];
    }

    /**
     * Every package version in the lock, nested ones included.
     *
     * @return array<string, list<string>>|null
     */
    public static function versionsState(string $content): ?array
    {
        $packages = NpmLock::parse($content);

        if ($packages === null) {
            return null;
        }

        $versions = [];

        foreach ($packages as $package) {
            $versions[$package->name][] = $package->version;
        }

        return array_map(static fn (array $list): array => array_values(array_unique($list)), $versions);
    }

    /**
     * name@version => where it comes from, whether it is pinned by a hash
     * and whether it runs an install script.
     *
     * @return array<string, array{name: string, version: string, host: string|null, integrity: bool, installScript: bool}>|null
     */
    public static function originsState(string $content): ?array
    {
        $packages = NpmLock::parse($content);

        if ($packages === null) {
            return null;
        }

        $origins = [];

        foreach ($packages as $package) {
            $origins[$package->name.'@'.$package->version] = self::origin($package);
        }

        ksort($origins);

        return $origins;
    }

    /**
     * @return array{name: string, version: string, host: string|null, integrity: bool, installScript: bool}
     */
    private static function origin(LockedPackage $package): array
    {
        $resolved = $package->extra['resolved'] ?? null;
        $host = null;

        if (is_string($resolved) && $resolved !== '') {
            $parts = parse_url($resolved);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            // Git and local sources have no registry host: keep their kind.
            $host = in_array($scheme, ['http', 'https'], true) ? strtolower((string) ($parts['host'] ?? '')) : ($scheme !== '' ? $scheme : 'other');
        }

        return [
            'name' => $package->name,
            'version' => $package->version,
            'host' => $host,
            'integrity' => is_string($package->extra['integrity'] ?? null) && $package->extra['integrity'] !== '',
            'installScript' => (bool) ($package->extra['installScript'] ?? false),
        ];
    }

    /**
     * Install scripts that came in during the period, packages from outside
     * the npm registry and registry packages without an integrity hash.
     *
     * @param  list<FileVersion>  $versions
     * @return list<array<string, mixed>>
     */
    private function signals(array $versions): array
    {
        $first = $versions === [] ? null : $versions[0]->state;
        $last = $versions === [] ? null : $versions[count($versions) - 1]->state;

        if (! is_array($last)) {
            return [];
        }

        $before = [];

        foreach (is_array($first) ? $first : [] as $origin) {
            if ($origin['installScript']) {
                $before[$origin['name']] = true;
            }
        }

        $signals = [];

        foreach ($last as $origin) {
            if ($origin['installScript'] && ! isset($before[$origin['name']])) {
                $signals[] = ['type' => 'install-script', 'package' => $origin['name'], 'version' => $origin['version'], 'date' => $this->firstDate($versions, $origin['name'])];
            }

            if ($origin['host'] !== null && ! in_array($origin['host'], self::REGISTRIES, true)) {
                $signals[] = ['type' => 'source', 'package' => $origin['name'], 'version' => $origin['version'], 'host' => $origin['host']];
            } elseif ($origin['host'] !== null && ! $origin['integrity']) {
                $signals[] = ['type' => 'no-integrity', 'package' => $origin['name'], 'version' => $origin['version']];
            }
        }

        return $signals;
    }

    /**
     * The date the package first had an install script, null when it was already there.
     *
     * @param  list<FileVersion>  $versions
     */
    private function firstDate(array $versions, string $name): ?string
    {
        foreach ($versions as $version) {
            foreach (is_array($version->state) ? $version->state : [] as $origin) {
                if ($origin['name'] === $name && $origin['installScript']) {
                    return $version->atStart ? null : $version->date;
                }
            }
        }

        return null;
    }
}
