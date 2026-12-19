<?php

namespace Jtargosz\Wrapped\Sections;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Jtargosz\Wrapped\Dependencies\LockHistory;
use Jtargosz\Wrapped\Dependencies\Manifest;
use Jtargosz\Wrapped\Dependencies\Version;
use Jtargosz\Wrapped\Dependencies\VersionTimeline;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Security\SupportPolicy;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Whether Laravel and PHP got security fixes during the period, and the
 * next date one of them stops getting them.
 *
 * PHP comes from config.platform.php in composer.json, which is what the
 * project says it runs on; without it, the PHP running Wrapped is used
 * (not for --path, where it says nothing about the other project).
 */
final class SupportSection implements Section
{
    public const ID = 'support';

    private const FRAMEWORK = 'laravel/framework';

    public function __construct(
        private LockHistory $history,
        private SupportPolicy $policy,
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
        $today = $context->clock->now()->format('Y-m-d');

        $lock = VersionTimeline::fromFileVersions(
            $this->history->versions($repository, $period, 'composer.lock', DependenciesSection::composerState(...), 'composer-versions'),
            static fn (mixed $state): array => is_array($state) ? $state : [],
        );
        $laravel = $this->laravel($lock, $period->toDate(), $notes);

        $manifest = $this->history->versions($repository, $period, 'composer.json', static fn (string $content): ?array => Manifest::composer($content), 'composer-manifest');
        $platform = VersionTimeline::fromFileVersions($manifest, static function (mixed $state): array {
            $branch = is_array($state) ? SupportPolicy::phpBranch($state['platformPhp'] ?? null) : null;

            return $branch === null ? [] : ['php' => [$branch]];
        });
        $php = $this->php($platform, $context->external, $period->toDate(), $notes);

        $next = null;

        foreach ([['laravel', $laravel], ['php', $php]] as [$subject, $facts]) {
            $until = is_array($facts) ? $facts['securityUntil'] : null;

            if ($until !== null && $until >= $today && ($next === null || $until < $next['date'])) {
                $next = [
                    'subject' => $subject,
                    'version' => $subject === 'laravel' ? (string) $facts['major'] : (string) $facts['version'],
                    'date' => $until,
                    'days' => ExposureCalculator::days($today, $until),
                ];
            }
        }

        return SectionResult::ok(self::ID, [
            'laravel' => $laravel,
            'php' => $php,
            'next' => $next,
            'verifiedAt' => $this->policy->verifiedAt(),
        ], $notes);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function laravel(VersionTimeline $lock, string $to, Notes $notes): ?array
    {
        $intervals = array_values(array_filter($lock->intervals(), static fn (array $interval): bool => $interval['name'] === self::FRAMEWORK));
        $version = $lock->last()[self::FRAMEWORK][0] ?? null;

        if ($version === null || Version::major($version) === null) {
            return null;
        }

        $major = (int) Version::major($version);
        $support = $this->policy->laravel($major);
        $unsupported = $this->unsupportedDays($intervals, $to, fn (string $value): ?array => Version::major($value) === null ? null : $this->policy->laravel((int) Version::major($value)));

        if ($support['status'] === SupportPolicy::UNKNOWN) {
            $notes->add(Note::info('support-policy-outdated', sprintf('Laravel %d is newer than the support dates Wrapped knows (checked %s); update the package.', $major, $this->policy->verifiedAt())));
        }

        return [
            'version' => Version::pretty($version),
            'major' => $major,
            'status' => $support['status'],
            'securityUntil' => $support['security'],
            'bugFixesUntil' => $support['bugFixes'],
            'supported' => SupportPolicy::supportedOn($support, $to),
            'unsupportedDays' => array_sum($unsupported),
            'unsupported' => $unsupported,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function php(VersionTimeline $platform, bool $external, string $to, Notes $notes): ?array
    {
        $branch = $platform->last()['php'][0] ?? null;
        $source = 'platform';

        if ($branch === null) {
            if ($external) {
                return null;
            }

            $branch = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
            $source = 'runtime';
        }

        $support = $this->policy->php($branch);
        $unsupported = $source === 'platform'
            ? $this->unsupportedDays(array_values(array_filter($platform->intervals(), static fn (array $interval): bool => $interval['name'] === 'php')), $to, fn (string $value): array => $this->policy->php($value))
            : [];

        if ($support['status'] === SupportPolicy::UNKNOWN) {
            $notes->add(Note::info('support-policy-outdated', sprintf('PHP %s is newer than the support dates Wrapped knows (checked %s); update the package.', $branch, $this->policy->verifiedAt())));
        }

        return [
            'version' => $branch,
            'source' => $source,
            'status' => $support['status'],
            'securityUntil' => $support['security'],
            'activeUntil' => $support['bugFixes'],
            'supported' => SupportPolicy::supportedOn($support, $to),
            'unsupportedDays' => $source === 'platform' ? array_sum($unsupported) : null,
            'unsupported' => $unsupported,
        ];
    }

    /**
     * Days each version was used after its security fixes ended, keyed by
     * major (Laravel) or branch (PHP). An interval runs to the day it was
     * replaced; an open one to the end of the period, inclusive.
     *
     * @param  list<array{name: string, version: string, from: string, to: string|null}>  $intervals
     * @param  callable(string): (array{status: string, security: string|null, bugFixes: string|null}|null)  $support
     * @return array<string, int>
     */
    private function unsupportedDays(array $intervals, string $periodTo, callable $support): array
    {
        $days = [];
        $utc = new DateTimeZone('UTC');

        foreach ($intervals as $interval) {
            $dates = $support($interval['version']);

            if ($dates === null || $dates['status'] === SupportPolicy::UNKNOWN) {
                continue;
            }

            $start = $interval['from'];

            if ($dates['status'] === SupportPolicy::KNOWN) {
                if ($dates['security'] === null) {
                    continue;
                }

                $ended = DateTimeImmutable::createFromFormat('!Y-m-d', $dates['security'], $utc);
                $dayAfter = $ended === false ? $dates['security'] : $ended->add(new DateInterval('P1D'))->format('Y-m-d');
                $start = max($start, $dayAfter);
            }

            $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $periodTo, $utc);
            $end = $interval['to'] ?? ($endDate === false ? $periodTo : $endDate->add(new DateInterval('P1D'))->format('Y-m-d'));
            $count = $start < $end ? ExposureCalculator::days($start, $end) : 0;

            if ($count > 0) {
                $key = $interval['name'] === 'php' ? $interval['version'] : (string) Version::major($interval['version']);
                $days[$key] = ($days[$key] ?? 0) + $count;
            }
        }

        return $days;
    }
}
