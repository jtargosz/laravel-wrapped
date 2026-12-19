<?php

namespace Jtargosz\Wrapped\Story;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Translation\Translator;
use Jtargosz\Wrapped\Code\CodeScanner;
use Jtargosz\Wrapped\Console\Format;
use Jtargosz\Wrapped\Dependencies\Version;
use Jtargosz\Wrapped\Sections\ActivitySection;
use Jtargosz\Wrapped\Sections\CodebaseSection;
use Jtargosz\Wrapped\Sections\CodeSecuritySection;
use Jtargosz\Wrapped\Sections\ComposerSecuritySection;
use Jtargosz\Wrapped\Sections\CryptoSection;
use Jtargosz\Wrapped\Sections\DbEncryptionSection;
use Jtargosz\Wrapped\Sections\DependenciesSection;
use Jtargosz\Wrapped\Sections\NpmSecuritySection;
use Jtargosz\Wrapped\Sections\SecretsSection;
use Jtargosz\Wrapped\Sections\SensitiveDataSection;
use Jtargosz\Wrapped\Sections\SupportSection;
use Jtargosz\Wrapped\Security\ComposerVersions;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Wrapped;

/**
 * Turns a snapshot into slides. This is the only place that decides what
 * is public: every output (console, page, cards, JSON, Markdown) takes the
 * story from here, so a private fact cannot leak through one of them.
 */
final class StoryBuilder
{
    private const NIGHT_HOURS = [22, 23, 0, 1, 2, 3, 4];

    private Hide $hide;

    /**
     * @param  array<string, int|float>  $thresholds
     */
    public function __construct(
        private Translator $translator,
        private Badges $badges,
        private array $thresholds,
    ) {
        $this->hide = new Hide;
    }

    public static function make(Translator $translator): self
    {
        $config = require __DIR__.'/../../resources/data/story.php';

        return new self($translator, Badges::fromFile(), (array) ($config['thresholds'] ?? []));
    }

    /**
     * @param  bool  $public  leave out every private slide and detail
     * @param  string  $today  Y-m-d, for ages such as "6 years old"
     */
    public function build(Snapshot $snapshot, bool $public, Hide $hide, string $today): Story
    {
        $this->hide = $hide;
        $activity = $snapshot->data(ActivitySection::ID);
        $codebase = $snapshot->data(CodebaseSection::ID);
        $dependencies = $snapshot->data(DependenciesSection::ID);
        $security = $snapshot->data(ComposerSecuritySection::ID);
        $npm = $snapshot->data(NpmSecuritySection::ID);
        $support = $snapshot->data(SupportSection::ID);
        $secrets = $snapshot->data(SecretsSection::ID);
        $code = $snapshot->data(CodeSecuritySection::ID);
        $crypto = $snapshot->data(CryptoSection::ID);
        $sensitive = $snapshot->data(SensitiveDataSection::ID);
        $db = $snapshot->data(DbEncryptionSection::ID);
        $period = is_array($snapshot->meta['period'] ?? null) ? $snapshot->meta['period'] : [];
        $periodLabel = (string) ($period['label'] ?? '');
        $project = $this->project($snapshot);

        $candidates = [
            $this->intro($project, $period),
            $this->commits($activity),
            $this->rhythm($activity),
            $this->streak($activity),
            $this->lines($activity, $public),
            $this->hotspot($activity),
            $this->birthday($activity, $today),
            $this->ai($activity),
            $this->bots($activity),
            $this->laravel($dependencies),
            $this->upgrades($dependencies),
            $this->packages($dependencies),
            $this->built($codebase),
            $this->tests($codebase),
            $this->todos($codebase, $today, $public),
            $this->securityPatched($security, $npm),
            $this->supplyChain($npm),
            $this->securitySupport($support),
            $this->secretsClean($secrets),
            $this->codeFixed($code),
            $this->securityWork($code),
            $this->cryptoStatus($crypto),
            $this->sensitiveMap($sensitive, $db),
            $this->privacyShipped($sensitive),
            $this->quantumSensitive($db),
        ];

        $badges = $this->badges($activity, $codebase, $security, $support, $npm, $secrets, $code, $crypto, $sensitive, $db);

        if ($badges !== []) {
            $candidates[] = new Slide('badges', 'badges', Slide::PUBLIC, $this->t('badges.title'), array_map(
                static fn (array $badge): string => $badge['name'].': '.$badge['text'],
                $badges
            ), ['badges' => $badges]);
        }

        $candidates[] = new Slide('outro', 'outro', Slide::PUBLIC, $this->t('outro.title', ['period' => $periodLabel]), [
            $this->t('outro.text'),
        ], ['url' => Wrapped::REPOSITORY_URL]);

        // Private slides: "only for you".
        $candidates[] = $this->people($activity);
        $candidates[] = $this->malicious($npm);
        $candidates[] = $this->secretsFound($secrets);
        $candidates[] = $this->codeOpen($code);
        $candidates[] = $this->cryptoDetails($crypto);
        $candidates[] = $this->sensitiveDetails($sensitive);
        $candidates[] = $this->dbEncryption($db);
        $candidates[] = $this->quantumMatrix($db);
        $candidates[] = $this->securityOpen($security, $npm);
        $candidates[] = $this->supplyChainReview($security, $npm);
        $candidates[] = $this->resolutions($security, $support, $npm, $secrets, $code, $crypto, $sensitive, $db);

        $slides = [];

        foreach ($candidates as $slide) {
            if ($slide !== null && (! $public || $slide->isPublic())) {
                $headline = $this->headline($slide);
                $slides[] = $headline !== null ? $slide->withHeadline($headline) : $slide;
            }
        }

        return new Story($public, $slides, $badges, [
            'schemaVersion' => Story::SCHEMA_VERSION,
            'project' => $project,
            'period' => $period,
            'generatedAt' => $snapshot->meta['generatedAt'] ?? null,
            'tool' => $snapshot->meta['tool'] ?? null,
            'hidden' => $hide->flags(),
        ]);
    }

    private function project(Snapshot $snapshot): string
    {
        return $this->hide->has(Hide::NAME)
            ? $this->t('hidden.project')
            : (string) ($snapshot->meta['project'] ?? $this->t('hidden.project'));
    }

    /**
     * @param  array<string, mixed>  $period
     */
    private function intro(string $project, array $period): Slide
    {
        $range = isset($period['from'], $period['to']) ? Format::range((string) $period['from'], (string) $period['to']) : '';

        return new Slide('intro', 'intro', Slide::PUBLIC, $this->t('intro.title', [
            'project' => $project,
            'period' => (string) ($period['label'] ?? ''),
        ]), [$this->t('intro.text', ['range' => $range])], ['project' => $project, 'period' => $period]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function commits(array $activity): ?Slide
    {
        $commits = (int) ($activity['commits'] ?? 0);

        if ($commits === 0) {
            return null;
        }

        $days = (int) ($activity['activeDays'] ?? 0);
        $people = (int) ($activity['people'] ?? 0);
        $lines = [
            $this->c('commits.text', $commits, ['days' => $this->c('commits.days', $days)]),
        ];

        if ($people > 0) {
            $lines[] = $this->c('commits.people', $people);
        }

        $month = is_array($activity['busiestMonth'] ?? null) ? $activity['busiestMonth'] : null;

        if ($month !== null && count((array) ($activity['months'] ?? [])) > 1) {
            $lines[] = $this->t('commits.busiest_month', ['month' => Format::month((string) $month['month'])]);
        }

        return new Slide('commits', 'big-number', Slide::PUBLIC, $this->t('commits.title'), $lines, [
            'commits' => $this->number($commits),
            'activeDays' => $this->number($days),
            'people' => $people,
            'months' => $this->hide->has(Hide::NUMBERS) ? [] : (array) ($activity['months'] ?? []),
            'busiestMonth' => $month['month'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function rhythm(array $activity): ?Slide
    {
        $commits = (int) ($activity['commits'] ?? 0);
        $hour = is_array($activity['busiestHour'] ?? null) ? $activity['busiestHour'] : null;

        if ($hour === null || $commits < (int) ($this->thresholds['rhythm_commits'] ?? 10)) {
            return null;
        }

        $nights = (int) ($activity['nights'] ?? 0);
        $weekends = (int) ($activity['weekends'] ?? 0);

        return new Slide('rhythm', 'heatmap', Slide::PUBLIC, $this->t('rhythm.title'), [
            $this->t('rhythm.text', [
                'weekday' => Format::weekday((int) $hour['weekday']).'s',
                'hour' => Format::hour((int) $hour['hour']),
            ]),
            $this->c('rhythm.nights', $nights),
            $this->c('rhythm.weekends', $weekends),
        ], [
            'heatmap' => (array) ($activity['heatmap'] ?? []),
            'busiestWeekday' => (int) $hour['weekday'],
            'busiestHour' => (int) $hour['hour'],
            'nights' => $this->number($nights),
            'weekends' => $this->number($weekends),
        ]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function streak(array $activity): ?Slide
    {
        $streak = is_array($activity['streak'] ?? null) ? $activity['streak'] : null;

        if ($streak === null || (int) $streak['days'] < (int) ($this->thresholds['streak_days'] ?? 3)) {
            return null;
        }

        $lines = [$this->c('streak.text', (int) $streak['days'], [
            'range' => Format::range((string) $streak['from'], (string) $streak['to']),
        ])];
        $break = is_array($activity['longestBreak'] ?? null) ? $activity['longestBreak'] : null;

        if ($break !== null) {
            $lines[] = $this->c('streak.break', (int) $break['days'], [
                'range' => Format::range((string) $break['from'], (string) $break['to']),
            ]);
        }

        return new Slide('streak', 'big-number', Slide::PUBLIC, $this->t('streak.title'), $lines, [
            'days' => (int) $streak['days'],
            'from' => $streak['from'],
            'to' => $streak['to'],
            'breakDays' => $break['days'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function lines(array $activity, bool $public): ?Slide
    {
        $lines = is_array($activity['lines'] ?? null) ? $activity['lines'] : [];
        $added = (int) ($lines['added'] ?? 0);
        $deleted = (int) ($lines['deleted'] ?? 0);

        if ($added + $deleted < (int) ($this->thresholds['lines'] ?? 100)) {
            return null;
        }

        $text = [
            $this->t('lines.text', ['added' => $this->n($added), 'deleted' => $this->n($deleted)]),
        ];
        $biggest = is_array($activity['biggestCommit'] ?? null) ? $activity['biggestCommit'] : null;

        if ($biggest !== null) {
            // Commit messages can name customers or bugs, so the subject stays private.
            $text[] = $public
                ? $this->c('lines.biggest', (int) $biggest['lines'])
                : $this->t('lines.biggest_subject', ['subject' => (string) $biggest['subject'], 'n' => $this->n((int) $biggest['lines'])]);
        }

        $text[] = $this->t('lines.note');

        return new Slide('lines', 'big-number', Slide::PUBLIC, $this->t('lines.title'), $text, [
            'added' => $this->number($added),
            'deleted' => $this->number($deleted),
            'biggestCommitLines' => $biggest !== null ? $this->number((int) $biggest['lines']) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function hotspot(array $activity): ?Slide
    {
        $top = is_array($activity['topFiles'][0] ?? null) ? $activity['topFiles'][0] : null;

        if ($top === null || (int) $top['commits'] < (int) ($this->thresholds['hotspot_commits'] ?? 3)) {
            return null;
        }

        $file = $this->hide->has(Hide::FILES) ? $this->t('hidden.file') : (string) $top['path'];

        return new Slide('hotspot', 'big-number', Slide::PUBLIC, $this->t('hotspot.title'), [
            $this->c('hotspot.text', (int) $top['commits'], ['file' => $file]),
        ], ['file' => $file, 'commits' => $this->number((int) $top['commits'])]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function birthday(array $activity, string $today): ?Slide
    {
        $birthday = is_array($activity['birthday'] ?? null) ? $activity['birthday'] : null;

        // In a shallow clone the first commit is only where the clone stops.
        if ($birthday === null || ($birthday['shallow'] ?? false)) {
            return null;
        }

        $date = (string) $birthday['date'];
        $years = $this->years($date, $today);

        return new Slide('birthday', 'big-number', Slide::PUBLIC, $this->t('birthday.title'), [
            $years < 1
                ? $this->t('birthday.born', ['date' => Format::day($date)])
                : $this->c('birthday.age', $years, ['date' => Format::day($date)]),
        ], ['date' => $date, 'years' => $years]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function ai(array $activity): ?Slide
    {
        $ai = is_array($activity['ai'] ?? null) ? $activity['ai'] : [];

        if ((int) ($ai['commits'] ?? 0) < (int) ($this->thresholds['ai_commits'] ?? 1)) {
            return null;
        }

        $lines = [$this->t('ai.text', ['share' => Format::percent((float) $ai['share'])])];

        foreach ((array) ($ai['agents'] ?? []) as $name => $count) {
            $lines[] = $this->c('ai.agent', (int) $count, ['name' => (string) $name]);
        }

        return new Slide('ai', 'big-number', Slide::PUBLIC, $this->t('ai.title'), $lines, [
            'share' => (float) $ai['share'],
            'commits' => $this->number((int) $ai['commits']),
            'agents' => $this->hide->has(Hide::NUMBERS) ? array_keys((array) $ai['agents']) : (array) $ai['agents'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function bots(array $activity): ?Slide
    {
        $bots = is_array($activity['bots'] ?? null) ? $activity['bots'] : [];
        $commits = (int) ($bots['commits'] ?? 0);

        if ($commits < (int) ($this->thresholds['bot_commits'] ?? 3)) {
            return null;
        }

        $lines = [$this->c('bots.text', $commits)];
        $dependencies = (int) ($bots['dependencyCommits'] ?? 0);

        if ($dependencies > 0) {
            $lines[] = $this->c('bots.dependencies', $dependencies);
        }

        return new Slide('bots', 'big-number', Slide::PUBLIC, $this->t('bots.title'), $lines, [
            'commits' => $this->number($commits),
            'dependencyCommits' => $this->number($dependencies),
            'names' => array_keys((array) ($bots['byName'] ?? [])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $dependencies
     */
    private function laravel(array $dependencies): ?Slide
    {
        $laravel = is_array($dependencies['laravel'] ?? null) ? $dependencies['laravel'] : null;

        if ($laravel === null || $laravel['end'] === null) {
            return null;
        }

        $lines = [];

        foreach ((array) ($laravel['majorUpgrades'] ?? []) as $upgrade) {
            $lines[] = $this->t('laravel.upgrade', [
                'from' => (string) $upgrade['from'],
                'to' => (string) $upgrade['to'],
                'date' => Format::day((string) $upgrade['date']),
            ]);
        }

        $lines[] = $laravel['start'] !== null && $laravel['start'] !== $laravel['end']
            ? $this->t('laravel.versions', ['start' => (string) $laravel['start'], 'end' => (string) $laravel['end']])
            : $this->t('laravel.stayed', ['version' => (string) $laravel['end']]);

        return new Slide('laravel', 'big-number', Slide::PUBLIC, $this->t('laravel.title'), $lines, [
            'start' => $laravel['start'],
            'end' => $laravel['end'],
            'majorUpgrades' => (array) ($laravel['majorUpgrades'] ?? []),
        ]);
    }

    /**
     * @param  array<string, mixed>  $dependencies
     */
    private function upgrades(array $dependencies): ?Slide
    {
        $items = [];

        foreach (['composer', 'npm'] as $ecosystem) {
            foreach ((array) ($dependencies[$ecosystem]['majorUpgrades'] ?? []) as $upgrade) {
                if ($upgrade['package'] === 'laravel/framework') {
                    continue;
                }

                $items[] = $upgrade + ['ecosystem' => $ecosystem];
            }
        }

        if ($items === []) {
            return null;
        }

        return new Slide('upgrades', 'list', Slide::PUBLIC, $this->t('upgrades.title'), array_map(
            fn (array $item): string => $this->t('upgrades.item', ['package' => $item['package'], 'from' => $item['from'], 'to' => $item['to']]),
            $items
        ), ['upgrades' => $items]);
    }

    /**
     * @param  array<string, mixed>  $dependencies
     */
    private function packages(array $dependencies): ?Slide
    {
        $added = [];
        $removed = [];

        foreach (['composer', 'npm'] as $ecosystem) {
            foreach ((array) ($dependencies[$ecosystem]['added'] ?? []) as $package) {
                $added[] = (string) $package['package'];
            }

            foreach ((array) ($dependencies[$ecosystem]['removed'] ?? []) as $package) {
                $removed[] = (string) $package['package'];
            }
        }

        if ($added === [] && $removed === []) {
            return null;
        }

        $lines = [];

        if ($added !== []) {
            $lines[] = $this->c('packages.added', count($added), ['list' => implode(', ', array_slice($added, 0, 6))]);
        }

        if ($removed !== []) {
            $lines[] = $this->c('packages.removed', count($removed), ['list' => implode(', ', array_slice($removed, 0, 6))]);
        }

        return new Slide('packages', 'list', Slide::PUBLIC, $this->t('packages.title'), $lines, [
            'added' => $added,
            'removed' => $removed,
        ]);
    }

    /**
     * @param  array<string, mixed>  $codebase
     */
    private function built(array $codebase): ?Slide
    {
        $built = is_array($codebase['built'] ?? null) ? $codebase['built'] : [];

        if ($built === []) {
            return null;
        }

        $lines = [];

        foreach (array_slice($built, 0, 6, true) as $type => $count) {
            $lines[] = $this->t('built.item', [
                'n' => $this->n((int) $count),
                'type' => $this->translator->choice('wrapped::story.types.'.$type, (int) $count),
            ]);
        }

        return new Slide('built', 'list', Slide::PUBLIC, $this->t('built.title'), $lines, [
            'built' => $this->hide->has(Hide::NUMBERS) ? array_keys($built) : $built,
        ]);
    }

    /**
     * @param  array<string, mixed>  $codebase
     */
    private function tests(array $codebase): ?Slide
    {
        $tests = is_array($codebase['tests'] ?? null) ? $codebase['tests'] : [];
        $start = (int) ($tests['start'] ?? 0);
        $end = (int) ($tests['end'] ?? 0);

        if ($end === 0) {
            return null;
        }

        $replace = ['start' => $this->n($start), 'end' => $this->n($end), 'difference' => $this->n(abs($end - $start))];
        $key = $end > $start ? 'tests.grew' : ($end < $start ? 'tests.shrank' : 'tests.same');

        return new Slide('tests', 'big-number', Slide::PUBLIC, $this->t('tests.title'), [$this->t($key, $replace)], [
            'start' => $this->number($start),
            'end' => $this->number($end),
        ]);
    }

    /**
     * @param  array<string, mixed>  $codebase
     */
    private function todos(array $codebase, string $today, bool $public): ?Slide
    {
        $todos = is_array($codebase['todos'] ?? null) ? $codebase['todos'] : [];
        $start = (int) ($todos['start'] ?? 0);
        $end = (int) ($todos['end'] ?? 0);

        if ($start === 0 && $end === 0) {
            return null;
        }

        $replace = ['start' => $this->n($start), 'end' => $this->n($end), 'difference' => $this->n(abs($end - $start))];
        $key = $end < $start ? 'todos.fewer' : ($end > $start ? 'todos.more' : 'todos.same');
        $lines = [$this->t($key, $replace)];
        $oldest = is_array($todos['oldest'] ?? null) ? $todos['oldest'] : null;
        $years = null;

        if ($oldest !== null) {
            $years = $this->years((string) $oldest['date'], $today);
            $lines[] = $this->c('todos.oldest', $years);

            // The file and the comment itself are the team's business.
            if (! $public && ! $this->hide->has(Hide::FILES)) {
                $lines[] = $this->t('todos.oldest_where', [
                    'file' => (string) $oldest['file'],
                    'line' => (string) $oldest['line'],
                    'date' => Format::day((string) $oldest['date']),
                ]);
            }
        }

        return new Slide('todos', 'big-number', Slide::PUBLIC, $this->t('todos.title'), $lines, [
            'start' => $this->number($start),
            'end' => $this->number($end),
            'oldestYears' => $years,
        ]);
    }

    /**
     * Good news only: vulnerabilities that updates fixed, as counts.
     * Package names and open ones stay private.
     *
     * @param  array<string, mixed>  $security
     * @param  array<string, mixed>  $npm
     */
    private function securityPatched(array $security, array $npm = []): ?Slide
    {
        ['summary' => $summary, 'ecosystems' => $ecosystems] = $this->patchedSummary($security, $npm);
        $patched = (int) $summary['patched'];

        if ($patched === 0) {
            return null;
        }

        $before = (int) $summary['patchedBefore'];
        $median = $summary['medianDaysToPatch'];
        $lines = [$this->c('security.patched', $patched, ['ecosystem' => implode(' and ', $ecosystems)])];

        if ($median !== null) {
            $lines[] = $this->c('security.median', (int) $median);
        }

        if ($before > 0) {
            $lines[] = $this->c('security.ahead', $before);
        }

        $severity = (array) $summary['severity']['patched'];
        unset($severity['unknown']);

        if ($severity !== []) {
            $lines[] = $this->t('security.severity', ['list' => implode(', ', array_map(
                fn (string $level, int $count): string => $this->n($count).' '.$level,
                array_keys($severity),
                array_values($severity)
            ))]);
        }

        return new Slide('security-patched', 'big-number', Slide::PUBLIC, $this->t('security.patched_title'), $lines, [
            'patched' => $this->number($patched),
            'patchedBefore' => $this->number($before),
            'medianDaysToPatch' => $median,
            'severity' => $this->hide->has(Hide::NUMBERS) ? array_keys($severity) : $severity,
        ]);
    }

    /**
     * The patched advisories of Composer and npm together, for the slide
     * and the badges.
     *
     * @param  array<string, mixed>  $security
     * @param  array<string, mixed>  $npm
     * @return array{summary: array<string, mixed>, ecosystems: list<string>}
     */
    private function patchedSummary(array $security, array $npm): array
    {
        $latest = [];
        $ecosystems = [];

        foreach (['Composer' => $security, 'npm' => $npm] as $name => $section) {
            $patched = array_values(array_filter(
                ExposureCalculator::latest(array_values(array_filter((array) ($section['exposures'] ?? []), 'is_array'))),
                static fn (array $exposure): bool => ($exposure['status'] ?? null) !== ExposureCalculator::OPEN
            ));

            if ($patched !== []) {
                $ecosystems[] = $name;
                $latest = [...$latest, ...$patched];
            }
        }

        return ['summary' => ComposerSecuritySection::summary($latest), 'ecosystems' => $ecosystems];
    }

    /**
     * Good news only: every npm version was checked and none was
     * malicious. With a malicious one there is no public slide at all.
     *
     * @param  array<string, mixed>  $npm
     */
    private function supplyChain(array $npm): ?Slide
    {
        if (! ($npm['checked'] ?? false) || (int) ($npm['summary']['malicious'] ?? 0) > 0 || (array) ($npm['malicious'] ?? []) !== []) {
            return null;
        }

        $versions = (int) ($npm['versions'] ?? 0);
        $sources = array_filter((array) ($npm['signals'] ?? []), static fn ($signal): bool => is_array($signal) && ($signal['type'] ?? null) === 'source');
        $lines = [$this->c('supply.checked', $versions)];

        if ($sources === []) {
            $lines[] = $this->t('supply.official');
        }

        return new Slide('supply-chain', 'big-number', Slide::PUBLIC, $this->t('supply.public_title'), $lines, [
            'versions' => $this->number($versions),
            'malicious' => 0,
            'officialOnly' => $sources === [],
        ]);
    }

    /**
     * Good news only: a complete scan found nothing.
     *
     * @param  array<string, mixed>  $secrets
     */
    private function secretsClean(array $secrets): ?Slide
    {
        if (! ($secrets['complete'] ?? false) || (array) ($secrets['findings'] ?? ['?']) !== [] || (int) ($secrets['commits'] ?? 0) === 0) {
            return null;
        }

        $commits = (int) $secrets['commits'];
        $files = (int) ($secrets['files'] ?? 0);

        return new Slide('secrets-clean', 'big-number', Slide::PUBLIC, $this->t('secrets.clean_title'), [
            $this->t('secrets.clean', ['commits' => $this->c('secrets.commits', $commits), 'files' => $this->c('secrets.files', $files)]),
            $this->t('secrets.clean_rules'),
        ], [
            'found' => 0,
            'commits' => $this->number($commits),
            'files' => $this->number($files),
        ]);
    }

    /**
     * Where secrets were committed, never what they are.
     *
     * @param  array<string, mixed>  $secrets
     */
    private function secretsFound(array $secrets): ?Slide
    {
        $found = array_values(array_filter((array) ($secrets['findings'] ?? []), 'is_array'));

        if ($found === []) {
            return null;
        }

        $inHead = count(array_filter($found, static fn (array $finding): bool => (bool) $finding['inHead']));
        $lines = [$this->c('secrets.found', count($found), ['head' => $this->n($inHead)])];

        foreach (array_slice($found, 0, 10) as $finding) {
            // A secret still in HEAD is shown where it is now.
            $file = (string) ($finding['inHead'] ? ($finding['headFile'] ?? $finding['file']) : $finding['file']);
            $line = $finding['inHead'] ? ($finding['headLine'] ?? null) : $finding['line'];
            $place = $this->hide->has(Hide::FILES) ? $this->t('hidden.file') : $file.($line !== null ? ':'.$line : '');
            $replace = [
                'name' => (string) $finding['name'],
                'place' => $place,
                'commit' => substr((string) $finding['commit'], 0, 7),
                'date' => $finding['date'] !== null ? Format::day((string) $finding['date']) : '',
                'fingerprint' => (string) $finding['fingerprint'],
            ];

            $lines[] = match (true) {
                $finding['commit'] === null => $this->t('secrets.item_head', $replace),
                (bool) $finding['inHead'] => $this->t('secrets.item_still', $replace),
                default => $this->t('secrets.item_history', $replace),
            };
        }

        if (count($found) > 10) {
            $lines[] = $this->t('security.open_more', ['n' => (string) (count($found) - 10)]);
        }

        $people = $this->hide->has(Hide::PEOPLE);
        $files = $this->hide->has(Hide::FILES);

        return new Slide('secrets-found', 'list', Slide::PRIVATE, $this->t('secrets.found_title'), $lines, [
            'findings' => array_map(static fn (array $finding): array => [
                'kind' => $finding['kind'],
                'rule' => $finding['rule'],
                'name' => $finding['name'],
                'fingerprint' => $finding['fingerprint'],
                'file' => $files ? null : $finding['file'],
                'line' => $files ? null : $finding['line'],
                'commit' => $finding['commit'],
                'date' => $finding['date'],
                'author' => $people ? null : $finding['author'],
                'inHead' => $finding['inHead'],
            ], $found),
        ]);
    }

    /**
     * Good news only: risks that were in the code at the start and are
     * gone, counted by check. What is still open stays private.
     *
     * @param  array<string, mixed>  $code
     */
    private function codeFixed(array $code): ?Slide
    {
        $byCheck = (array) ($code['summary']['fixedByCheck'] ?? []);
        $fixed = (int) array_sum($byCheck);

        if (! ($code['complete'] ?? false) || $fixed === 0) {
            return null;
        }

        $lines = [];

        foreach ($byCheck as $check => $count) {
            $lines[] = $this->t('code.fixed_item', ['what' => $this->c('code.checks.'.$check, (int) $count)]);
        }

        return new Slide('code-fixed', 'list', Slide::PUBLIC, $this->t('code.fixed_title'), $lines, [
            'fixed' => $this->number($fixed),
            'fixedByCheck' => $this->hide->has(Hide::NUMBERS) ? array_keys($byCheck) : $byCheck,
        ]);
    }

    /**
     * Security commits and new security code, as numbers only.
     *
     * @param  array<string, mixed>  $code
     */
    private function securityWork(array $code): ?Slide
    {
        $commits = (int) ($code['commits']['count'] ?? 0);
        $advisories = (int) ($code['commits']['advisories'] ?? 0);
        $lines = [];
        $values = [];

        if ($commits > 0) {
            $lines[] = $this->c('code.work_commits', $commits);
            $values['commits'] = $this->number($commits);
        }

        if ($advisories > 0) {
            $lines[] = $this->c('code.work_advisories', $advisories);
            $values['advisories'] = $this->number($advisories);
        }

        foreach ((array) ($code['securityCode'] ?? []) as $key => $counts) {
            $added = (int) ($counts['end'] ?? 0) - (int) ($counts['start'] ?? 0);

            if ($added > 0 && ($code['start'] ?? null) !== null) {
                $lines[] = $this->c('code.work_code.'.$key, $added);
                $values[(string) $key] = $this->number($added);
            }
        }

        if ($lines === []) {
            return null;
        }

        return new Slide('security-work', 'list', Slide::PUBLIC, $this->t('code.work_title'), $lines, $values);
    }

    /**
     * Open code risks with the place and, from `git blame`, who added them
     * and whether an AI agent was the author or a co-author.
     *
     * @param  array<string, mixed>  $code
     */
    private function codeOpen(array $code): ?Slide
    {
        $open = array_values(array_filter((array) ($code['open'] ?? []), 'is_array'));

        if ($open === []) {
            return null;
        }

        $new = count(array_filter($open, static fn (array $issue): bool => ($issue['new'] ?? false) === true));
        $lines = [$this->c('code.open', count($open), ['new' => $this->n($new)])];
        $files = $this->hide->has(Hide::FILES);
        $people = $this->hide->has(Hide::PEOPLE);

        foreach (array_slice($open, 0, 10) as $issue) {
            $line = $this->t('code.open_item', [
                'place' => $files ? $this->t('hidden.file') : $issue['file'].($issue['line'] !== null ? ':'.$issue['line'] : ''),
                'message' => (string) $issue['message'],
            ]);

            if (($issue['date'] ?? null) !== null) {
                $agents = implode(', ', (array) ($issue['agents'] ?? []));
                $key = ($agents !== '' ? 'code.origin_ai' : 'code.origin').($people ? '_hidden' : '');
                $line .= ' · '.$this->t($key, [
                    'date' => Format::day((string) $issue['date']),
                    'author' => (string) $issue['author'],
                    'agents' => $agents,
                ]);
            }

            $lines[] = $line;
        }

        if (count($open) > 10) {
            $lines[] = $this->t('security.open_more', ['n' => (string) (count($open) - 10)]);
        }

        return new Slide('code-open', 'list', Slide::PRIVATE, $this->t('code.open_title'), $lines, [
            'open' => array_map(static fn (array $issue): array => [
                'check' => $issue['check'],
                'file' => $files ? null : $issue['file'],
                'line' => $files ? null : $issue['line'],
                'message' => $issue['message'],
                'new' => $issue['new'] ?? null,
                'commit' => $issue['commit'] ?? null,
                'date' => $issue['date'] ?? null,
                'author' => $people ? null : ($issue['author'] ?? null),
                'agents' => $issue['agents'] ?? [],
                'fingerprint' => $issue['fingerprint'],
            ], $open),
        ]);
    }

    /**
     * One status per category, no places. A weak cipher is a risk, so the
     * legacy line is shown only when there is none.
     *
     * @param  array<string, mixed>  $crypto
     */
    private function cryptoStatus(array $crypto): ?Slide
    {
        $categories = is_array($crypto['categories'] ?? null) ? $crypto['categories'] : null;

        if ($categories === null) {
            return null;
        }

        $symmetric = (array) $categories['symmetric'];
        $passwords = (array) $categories['passwords'];
        $signatures = (array) $categories['signatures'];
        $transport = (array) $categories['transport'];
        $lines = [];

        $lines[] = match (true) {
            $symmetric['status'] !== CryptoSection::READY => $this->t('crypto.symmetric_unknown', ['cipher' => (string) $symmetric['cipher']]),
            (bool) $symmetric['aes256'] => $this->t('crypto.symmetric_ready'),
            default => $this->t('crypto.symmetric_aes128'),
        };
        $lines[] = $this->t($passwords['status'] === CryptoSection::READY ? 'crypto.passwords_ready' : 'crypto.passwords_unknown', ['driver' => (string) $passwords['driver']]);

        $packages = array_map(static fn (array $package): string => $package['name'].' '.$package['short'], (array) $signatures['packages']);
        $lines[] = match (true) {
            $signatures['status'] === CryptoSection::READY => $this->t('crypto.signatures_ready'),
            $packages !== [] => $this->t('crypto.signatures_packages', ['list' => implode(', ', array_slice(array_values(array_unique($packages)), 0, 2))]),
            default => $this->t('crypto.signatures_code'),
        };
        $lines[] = match ($transport['status']) {
            CryptoSection::READY => $this->t('crypto.transport_ready'),
            CryptoSection::MIGRATE => $this->t('crypto.transport_migrate', ['version' => (string) ($transport['openssl'] ?? $transport['curl'])]),
            default => $this->t('crypto.transport_unknown'),
        };

        if ($categories['legacy']['status'] === CryptoSection::READY) {
            $lines[] = $this->t('crypto.legacy_ready');
        }

        $lines[] = $this->t('crypto.disclaimer');

        return new Slide('crypto-status', 'list', Slide::PUBLIC, $this->t('crypto.title'), $lines, [
            'symmetric' => $symmetric['aes256'] ? 'aes-256' : ($symmetric['status'] === CryptoSection::READY ? 'aes-128' : 'unknown'),
            'passwords' => $passwords['status'],
            'signatures' => $signatures['status'],
            'transport' => $transport['status'],
            'legacy' => $categories['legacy']['status'] === CryptoSection::READY ? CryptoSection::READY : null,
            'footnote' => $this->t('crypto.disclaimer'),
        ]);
    }

    /**
     * Where the cryptography is: config values, packages and code places.
     *
     * @param  array<string, mixed>  $crypto
     */
    private function cryptoDetails(array $crypto): ?Slide
    {
        $categories = is_array($crypto['categories'] ?? null) ? $crypto['categories'] : null;

        if ($categories === null) {
            return null;
        }

        $files = $this->hide->has(Hide::FILES);
        $source = fn (string $value): string => $value === 'default' ? $this->t('crypto.default') : $value;
        $lines = [
            $this->t('crypto.details_cipher', ['cipher' => (string) $categories['symmetric']['cipher'], 'source' => $source((string) $categories['symmetric']['source'])]),
            $this->t('crypto.details_hashing', ['driver' => (string) $categories['passwords']['driver'], 'source' => $source((string) $categories['passwords']['source'])]),
        ];

        foreach ((array) $categories['signatures']['packages'] as $package) {
            $lines[] = $this->t('crypto.details_package', ['package' => (string) $package['package'], 'uses' => (string) $package['uses']]);
        }

        if ($categories['signatures']['jwtAlgorithm'] !== null) {
            $lines[] = $this->t('crypto.details_jwt', ['algorithm' => (string) $categories['signatures']['jwtAlgorithm']]);
        }

        $places = [];

        foreach (['legacy', 'symmetric', 'signatures'] as $category) {
            foreach ((array) ($categories[$category]['places'] ?? []) as $place) {
                $places[] = $place + ['category' => $category];
                $lines[] = $this->t('crypto.details_place', [
                    'place' => $files ? $this->t('hidden.file') : $place['file'].':'.$place['line'],
                    'message' => (string) $place['message'],
                ]);
            }
        }

        $transport = (array) $categories['transport'];
        $lines[] = $this->t('crypto.details_tls', [
            'openssl' => (string) ($transport['openssl'] ?? '?'),
            'curl' => (string) ($transport['curlLibrary'] ?? '?'),
            'needed' => (string) $transport['needed'],
        ]);
        $lines[] = $this->t('crypto.details_dates', ['deprecated' => (string) $crypto['deprecatedAfter'], 'disallowed' => (string) $crypto['disallowedAfter']]);
        $lines[] = $this->t('crypto.disclaimer');

        return new Slide('crypto-details', 'list', Slide::PRIVATE, $this->t('crypto.details_title'), $lines, [
            'categories' => array_map(static fn ($category): string => (string) ($category['status'] ?? ''), $categories),
            'places' => $files ? [] : $places,
            'packages' => (array) $categories['signatures']['packages'],
            'references' => (array) ($crypto['references'] ?? []),
            'footnote' => $this->t('crypto.disclaimer'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $crypto
     * @return list<array<string, mixed>>
     */
    private function cryptoResolutions(array $crypto): array
    {
        $categories = is_array($crypto['categories'] ?? null) ? $crypto['categories'] : null;

        if ($categories === null) {
            return [];
        }

        $items = [];
        $weak = count((array) $categories['legacy']['places']);

        if ($weak > 0) {
            $items[] = ['type' => 'weak-cipher', 'line' => $this->c('resolutions.weak_cipher', $weak)];
        }

        $symmetric = (array) $categories['symmetric'];

        if ($symmetric['status'] === CryptoSection::READY && str_starts_with((string) $symmetric['cipher'], 'AES-128')) {
            $items[] = ['type' => 'aes-256', 'warning' => 're-encrypt', 'line' => $this->t('resolutions.aes128_cipher')];
        }

        if ((array) $symmetric['places'] !== []) {
            $items[] = ['type' => 'aes-256-code', 'line' => $this->c('resolutions.aes128_code', count((array) $symmetric['places']))];
        }

        $signatures = (array) $categories['signatures'];

        if ($signatures['status'] === CryptoSection::MIGRATE) {
            $list = array_map(static fn (array $package): string => $package['name'].' ('.$package['uses'].')', (array) $signatures['packages']);

            if ((array) $signatures['places'] !== []) {
                $list[] = $this->c('code.checks.crypto-asymmetric', count((array) $signatures['places']));
            }

            $items[] = ['type' => 'pqc-inventory', 'line' => $this->t('resolutions.signatures', ['list' => implode(', ', $list)])];
        }

        $transport = (array) $categories['transport'];

        if ($transport['status'] === CryptoSection::MIGRATE) {
            $items[] = ['type' => 'openssl', 'line' => $this->t('resolutions.tls', ['needed' => (string) $transport['needed'], 'version' => (string) ($transport['openssl'] ?? $transport['curl'])])];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $crypto
     */
    private function quantum(array $crypto, bool $ready): bool
    {
        $categories = is_array($crypto['categories'] ?? null) ? $crypto['categories'] : null;

        if ($categories === null || ! ($categories['symmetric']['aes256'] ?? false)) {
            return false;
        }

        if (! $ready) {
            foreach ($categories as $category) {
                if (($category['status'] ?? null) === CryptoSection::UNKNOWN) {
                    return false;
                }
            }

            return true;
        }

        return $categories['signatures']['status'] === CryptoSection::READY
            && $categories['transport']['status'] === CryptoSection::READY
            && $categories['legacy']['status'] === CryptoSection::READY;
    }

    /**
     * Good news only: every sensitive field is encrypted or hashed in its
     * model and none goes to a log. Categories only with
     * cards.show_sensitive_categories.
     *
     * @param  array<string, mixed>  $sensitive
     * @param  array<string, mixed>  $db  rows counted in the database, when it was read
     */
    private function sensitiveMap(array $sensitive, array $db = []): ?Slide
    {
        $summary = (array) ($sensitive['summary'] ?? []);
        $fields = (int) ($summary['fields'] ?? 0);
        // Rows saved before the cast stay plaintext; then "all encrypted" is not true.
        $plaintextRows = array_sum(array_map(static fn (array $column): int => (int) ($column['plaintext'] ?? 0), (array) ($db['coverage'] ?? [])));

        if ($fields === 0 || (int) ($summary['protected'] ?? 0) !== $fields || (int) ($summary['logged'] ?? 0) > 0 || $plaintextRows > 0) {
            return null;
        }

        $lines = [$this->c('sensitive.map', $fields)];

        if (($sensitive['showCategories'] ?? false) === true) {
            $lines[] = $this->t('sensitive.map_categories', ['list' => implode(', ', array_values((array) ($sensitive['categoryNames'] ?? [])))]);
        }

        $lines[] = $this->t('crypto.disclaimer');

        return new Slide('sensitive-map', 'big-number', Slide::PUBLIC, $this->t('sensitive.map_title'), $lines, [
            'fields' => $this->number($fields),
            'encrypted' => 1.0,
            'categories' => ($sensitive['showCategories'] ?? false) === true ? array_keys((array) ($sensitive['categoryNames'] ?? [])) : [],
            'footnote' => $this->t('crypto.disclaimer'),
        ]);
    }

    /**
     * Privacy features the period added, as facts without field names.
     *
     * @param  array<string, mixed>  $sensitive
     */
    private function privacyShipped(array $sensitive): ?Slide
    {
        $lines = [];

        foreach ((array) ($sensitive['shipped'] ?? []) as $signal) {
            $lines[] = $this->t('sensitive.signal.'.$signal);
        }

        $encrypted = (int) ($sensitive['summary']['encryptedThisPeriod'] ?? 0);
        $dropped = (int) ($sensitive['summary']['dropped'] ?? 0);

        if ($encrypted > 0) {
            $lines[] = $this->c('sensitive.encrypted_this_period', $encrypted);
        }

        if ($dropped > 0) {
            $lines[] = $this->c('sensitive.dropped_public', $dropped);
        }

        if ($lines === []) {
            return null;
        }

        return new Slide('privacy-shipped', 'list', Slide::PUBLIC, $this->t('sensitive.shipped_title'), $lines, [
            'signals' => array_values((array) ($sensitive['shipped'] ?? [])),
            'encryptedThisPeriod' => $this->number($encrypted),
            'dropped' => $this->number($dropped),
        ]);
    }

    /**
     * Every sensitive field with its status and the places that expose it.
     *
     * @param  array<string, mixed>  $sensitive
     */
    private function sensitiveDetails(array $sensitive): ?Slide
    {
        $fields = array_values(array_filter((array) ($sensitive['fields'] ?? []), 'is_array'));

        if ($fields === []) {
            return null;
        }

        $files = $this->hide->has(Hide::FILES);
        $names = (array) ($sensitive['categoryNames'] ?? []);
        $place = fn (array $where): string => $files ? $this->t('hidden.file') : $where['file'].($where['line'] !== null ? ':'.$where['line'] : '');
        $lines = [$this->t('sensitive.details_summary', [
            'protected' => $this->n((int) $sensitive['summary']['protected']),
            'fields' => $this->n((int) $sensitive['summary']['fields']),
        ])];

        foreach (array_slice($fields, 0, 12) as $field) {
            $parts = [$this->t('sensitive.field', [
                'field' => $field['table'].'.'.$field['column'],
                'category' => (string) ($names[$field['category']] ?? $field['category']),
                'status' => $this->t('sensitive.status.'.$field['status']),
            ])];

            if ($field['logged'] !== []) {
                $parts[] = $this->t('sensitive.logged', ['places' => implode(', ', array_map($place, $field['logged']))]);
            }

            if ($field['massAssigned'] !== []) {
                $parts[] = $this->t('sensitive.assignable', ['places' => implode(', ', array_map($place, $field['massAssigned']))]);
            }

            if ($field['hidden'] === false && $field['status'] !== SensitiveDataSection::HASHED) {
                $parts[] = $this->t('sensitive.visible');
            }

            $lines[] = implode(', ', $parts);
        }

        if (count($fields) > 12) {
            $lines[] = $this->t('security.open_more', ['n' => (string) (count($fields) - 12)]);
        }

        if ((int) ($sensitive['summary']['dropped'] ?? 0) > 0) {
            $lines[] = $this->c('sensitive.dropped', (int) $sensitive['summary']['dropped']);
        }

        $lines[] = $this->t('crypto.disclaimer');

        return new Slide('sensitive-details', 'list', Slide::PRIVATE, $this->t('sensitive.details_title'), $lines, [
            'fields' => array_map(static fn (array $field): array => $files ? array_diff_key($field, array_flip(['migration', 'line', 'modelFile', 'logged', 'massAssigned'])) : $field, $fields),
            'summary' => (array) $sensitive['summary'],
            'signals' => (array) ($sensitive['signals']['end'] ?? []),
            'footnote' => $this->t('crypto.disclaimer'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $sensitive
     * @return list<array<string, mixed>>
     */
    private function sensitiveResolutions(array $sensitive): array
    {
        $fields = array_values(array_filter((array) ($sensitive['fields'] ?? []), 'is_array'));
        $name = static fn (array $field): string => $field['table'].'.'.$field['column'];
        $place = static fn (array $where): string => $where['file'].($where['line'] !== null ? ':'.$where['line'] : '');
        $items = [];

        $plaintext = array_values(array_filter($fields, static fn (array $field): bool => $field['status'] === SensitiveDataSection::PLAINTEXT));

        if ($plaintext !== []) {
            $items[] = ['type' => 'encrypt-fields', 'fields' => array_map($name, $plaintext), 'warning' => 'backup-and-batches', 'line' => $this->t('resolutions.sensitive_encrypt', ['list' => implode(', ', array_map($name, $plaintext))])];
        }

        $noModel = array_values(array_filter($fields, static fn (array $field): bool => $field['status'] === SensitiveDataSection::NO_MODEL));

        if ($noModel !== []) {
            $items[] = ['type' => 'find-readers', 'fields' => array_map($name, $noModel), 'line' => $this->t('resolutions.sensitive_no_model', ['list' => implode(', ', array_map($name, $noModel))])];
        }

        $logged = array_values(array_filter($fields, static fn (array $field): bool => $field['logged'] !== []));

        if ($logged !== []) {
            $places = array_values(array_unique(array_merge(...array_map(static fn (array $field): array => array_map($place, $field['logged']), $logged))));
            $items[] = ['type' => 'stop-logging', 'fields' => array_map($name, $logged), 'line' => $this->t('resolutions.sensitive_logged', ['list' => implode(', ', array_map($name, $logged)), 'places' => implode(', ', $places)])];
        }

        $byModel = [];

        foreach ($fields as $field) {
            if ($field['model'] !== null) {
                $byModel[(string) $field['model']][] = $field;
            }
        }

        foreach ($byModel as $model => $modelFields) {
            $visible = array_values(array_filter($modelFields, static fn (array $field): bool => $field['hidden'] === false && $field['status'] !== SensitiveDataSection::HASHED));

            if ($visible !== []) {
                $items[] = ['type' => 'hide', 'model' => $model, 'line' => $this->t('resolutions.sensitive_hidden', ['list' => implode(', ', array_column($visible, 'column')), 'model' => class_basename($model)])];
            }

            $assigned = array_values(array_filter($modelFields, static fn (array $field): bool => $field['massAssigned'] !== []));

            if ($assigned !== []) {
                $items[] = ['type' => 'validated', 'model' => $model, 'line' => $this->t('resolutions.sensitive_mass', [
                    'model' => class_basename($model),
                    'places' => implode(', ', array_values(array_unique(array_map($place, $assigned[0]['massAssigned'])))),
                    'list' => implode(', ', array_column($assigned, 'column')),
                ])];
            }
        }

        return $items;
    }

    /**
     * Rows really encrypted in the database, by column. Counts only.
     *
     * @param  array<string, mixed>  $db
     */
    private function dbEncryption(array $db): ?Slide
    {
        if ($db === [] || (array) ($db['matrix'] ?? []) === []) {
            return null;
        }

        $read = (bool) ($db['database']['read'] ?? false);
        $summary = (array) ($db['summary'] ?? []);
        $lines = [];

        if (! $read) {
            $lines[] = $this->t('db.not_read.'.($db['database']['reason'] ?? 'error'));
        } elseif ($summary['share'] !== null) {
            $lines[] = $this->t('db.summary', ['share' => Format::share((float) $summary['share']), 'plaintext' => $this->c('db.rows', (int) $summary['plaintextRows'])]);
        }

        foreach (array_slice((array) ($db['coverage'] ?? []), 0, 12) as $column) {
            $field = $column['table'].'.'.$column['column'].($column['source'] === 'database' ? $this->t('db.only_in_database') : '');

            $lines[] = match (true) {
                $column['rows'] === null => $this->t('db.column_uncounted', ['field' => $field]),
                $column['status'] === SensitiveDataSection::ENCRYPTED => $this->t('db.column_encrypted', [
                    'field' => $field,
                    'share' => $column['share'] === null ? '–' : Format::share((float) $column['share']),
                    'plaintext' => $this->c('db.rows', (int) $column['plaintext']),
                ]),
                default => $this->t('db.column_plain', ['field' => $field, 'rows' => $this->c('db.rows', (int) $column['rows'])]),
            };
        }

        return new Slide('db-encryption', 'big-number', Slide::PRIVATE, $this->t('db.title'), $lines, [
            'share' => $read ? $summary['share'] : null,
            'rows' => $this->number((int) ($summary['rows'] ?? 0)),
            'plaintextRows' => $this->number((int) ($summary['plaintextRows'] ?? 0)),
            'coverage' => array_values((array) ($db['coverage'] ?? [])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $db
     */
    private function quantumMatrix(array $db): ?Slide
    {
        $matrix = (array) ($db['matrix'] ?? []);

        if ($matrix === []) {
            return null;
        }

        $status = fn (string $value): string => $this->t('db.status.'.$value);
        $lines = [$this->t('db.matrix_intro')];

        foreach ($matrix as $category => $row) {
            $lines[] = $this->t('db.matrix_row', [
                'category' => (string) ($db['categoryNames'][$category] ?? $category),
                'rest' => $status((string) $row['rest']['status']),
                'transport' => $status((string) $row['transport']),
                'backups' => $status((string) $row['backups']),
                'integrations' => $status((string) $row['integrations']),
                'signatures' => $status((string) $row['signatures']),
            ]);
        }

        $probe = is_array($db['probe'] ?? null) ? $db['probe'] : null;

        if ($probe !== null) {
            $lines[] = $this->t('db.probe.'.$probe['status'], [
                'host' => (string) ($probe['host'] ?? ''),
                'group' => (string) ($probe['group'] ?? $probe['protocol'] ?? '?'),
                'reason' => (string) ($probe['reason'] ?? ''),
            ]);
        }

        $lines[] = $this->t('crypto.disclaimer');

        return new Slide('quantum-matrix', 'list', Slide::PRIVATE, $this->t('db.matrix_title'), $lines, [
            'matrix' => $matrix,
            'transport' => $db['transport'] ?? null,
            'backups' => $db['backups'] ?? null,
            'integrations' => $db['integrations'] ?? null,
            'probe' => $probe,
            'footnote' => $this->t('crypto.disclaimer'),
        ]);
    }

    /**
     * Good news only: every cell of the matrix is ready.
     *
     * @param  array<string, mixed>  $db
     */
    private function quantumSensitive(array $db): ?Slide
    {
        $matrix = (array) ($db['matrix'] ?? []);

        if ($matrix === []) {
            return null;
        }

        foreach ($matrix as $row) {
            foreach (['transport', 'backups', 'integrations', 'signatures'] as $column) {
                if ($row[$column] !== DbEncryptionSection::READY) {
                    return null;
                }
            }

            if ($row['rest']['status'] !== DbEncryptionSection::READY) {
                return null;
            }
        }

        $lines = [$this->t('db.safe')];

        if (($db['showCategories'] ?? false) === true) {
            $lines[] = $this->t('db.safe_categories', ['list' => implode(', ', array_values((array) ($db['categoryNames'] ?? [])))]);
        }

        $lines[] = $this->t('crypto.disclaimer');

        return new Slide('quantum-sensitive', 'list', Slide::PUBLIC, $this->t('db.safe_title'), $lines, [
            'ready' => true,
            'footnote' => $this->t('crypto.disclaimer'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $db
     * @return list<array<string, mixed>>
     */
    private function dbResolutions(array $db): array
    {
        $items = [];

        foreach ((array) ($db['coverage'] ?? []) as $column) {
            if ($column['status'] !== SensitiveDataSection::ENCRYPTED || (int) ($column['plaintext'] ?? 0) === 0) {
                continue;
            }

            $field = $column['table'].'.'.$column['column'];

            if (($column['cast'] ?? null) === 'encrypted') {
                $code = sprintf(
                    "DB::table('%1\$s')->whereNotNull('%2\$s')->where('%2\$s', 'not like', '%3\$s%%')->chunkById(500, fn (\$rows) => \$rows->each(fn (\$row) => DB::table('%1\$s')->where('id', \$row->id)->update(['%2\$s' => Crypt::encryptString(\$row->%2\$s)])))",
                    $column['table'],
                    $column['column'],
                    DbEncryptionSection::PREFIX
                );
                $items[] = ['type' => 'encrypt-rows', 'field' => $field, 'rows' => (int) $column['plaintext'], 'code' => $code, 'warning' => 'backup-copy-consent', 'line' => $this->t('resolutions.db_rows', ['n' => $this->n((int) $column['plaintext']), 'field' => $field, 'code' => $code])];
            } else {
                $items[] = ['type' => 'encrypt-rows', 'field' => $field, 'rows' => (int) $column['plaintext'], 'warning' => 'backup-copy-consent', 'line' => $this->t('resolutions.db_rows_generic', ['n' => $this->n((int) $column['plaintext']), 'field' => $field, 'cast' => (string) ($column['cast'] ?? '?')])];
            }
        }

        $matrix = (array) ($db['matrix'] ?? []);
        $atRisk = array_filter($matrix, static fn (array $row): bool => $row['rest']['status'] === DbEncryptionSection::MIGRATE);

        if ($atRisk !== [] && ! ($db['retention'] ?? false)) {
            $items[] = ['type' => 'retention', 'line' => $this->t('resolutions.retention')];
        }

        if (($db['transport']['status'] ?? null) === DbEncryptionSection::MIGRATE) {
            $items[] = ['type' => 'db-tls', 'warning' => 'consent', 'line' => $this->t('resolutions.db_tls')];
        }

        if (($db['backups']['status'] ?? null) === DbEncryptionSection::MIGRATE) {
            $items[] = ['type' => 'backups', 'line' => $this->t('resolutions.backups')];
        }

        $hosts = (array) ($db['integrations']['hosts'] ?? []);

        if (($db['integrations']['status'] ?? null) === DbEncryptionSection::UNKNOWN && $hosts !== []) {
            $items[] = ['type' => 'probe', 'hosts' => $hosts, 'line' => $this->t('resolutions.probe', ['hosts' => implode(', ', $hosts)])];
        }

        return $items;
    }

    /**
     * A malicious version was in package-lock.json. Wrapped only reports
     * it, with the steps OSV.dev gives; it changes nothing itself.
     *
     * @param  array<string, mixed>  $npm
     */
    private function malicious(array $npm): ?Slide
    {
        $found = ExposureCalculator::latest(array_values(array_filter((array) ($npm['malicious'] ?? []), 'is_array')));

        if ($found === []) {
            return null;
        }

        $lines = [];

        foreach ($found as $exposure) {
            $lines[] = $this->t($exposure['end'] === null ? 'malicious.still' : 'malicious.was', [
                'package' => (string) $exposure['package'],
                'versions' => implode(', ', (array) $exposure['versions']),
                'from' => Format::day((string) $exposure['start']),
                'to' => $exposure['end'] !== null ? Format::day((string) $exposure['end']) : '',
                'id' => (string) $exposure['advisory']['id'],
            ]);
        }

        $lines[] = $this->t('malicious.compromised');
        $lines[] = $this->t('malicious.remove');
        $lines[] = $this->t('malicious.only_reports');

        return new Slide('malicious', 'list', Slide::PRIVATE, $this->t('malicious.title'), $lines, [
            'packages' => array_map(static fn (array $exposure): array => [
                'package' => $exposure['package'],
                'versions' => $exposure['versions'],
                'from' => $exposure['start'],
                'startedBefore' => $exposure['startedBefore'],
                'to' => $exposure['end'],
                'advisory' => $exposure['advisory']['id'],
                'aliases' => ($exposure['advisory']['ghsa'] ?? null) !== null ? [$exposure['advisory']['ghsa']] : [],
                'published' => $exposure['advisory']['published'],
                'link' => $exposure['advisory']['link'],
            ], $found),
        ]);
    }

    /**
     * Public when Laravel and PHP got security fixes all period; any day
     * without them makes the slide private.
     *
     * @param  array<string, mixed>  $support
     */
    private function securitySupport(array $support): ?Slide
    {
        $laravel = is_array($support['laravel'] ?? null) ? $support['laravel'] : null;
        $php = is_array($support['php'] ?? null) ? $support['php'] : null;

        if ($laravel === null && $php === null) {
            return null;
        }

        $next = is_array($support['next'] ?? null) ? $support['next'] : null;
        $nextName = $next === null ? null : ($next['subject'] === 'laravel' ? 'Laravel ' : 'PHP ').$next['version'];
        $lines = [];

        if ($next !== null) {
            $lines[] = $this->c('support.next', (int) $next['days'], ['what' => (string) $nextName, 'date' => Format::day((string) $next['date'])]);
        }

        foreach (['Laravel' => $laravel, 'PHP' => $php] as $label => $facts) {
            if ($facts === null) {
                continue;
            }

            $name = $label.' '.($label === 'Laravel' ? $facts['major'] : $facts['version']);

            if ($name === $nextName) {
                continue;
            }

            $runtime = ($facts['source'] ?? null) === 'runtime';

            $lines[] = match (true) {
                $facts['status'] === 'unknown' => $this->t('support.unknown', ['what' => $name]),
                ! $facts['supported'] && $facts['securityUntil'] === null => $this->t('support.ended_long', ['what' => $name]),
                ! $facts['supported'] => $this->t('support.ended', ['what' => $name, 'date' => Format::day((string) $facts['securityUntil'])]),
                default => $this->t($runtime ? 'support.until_runtime' : 'support.until', ['what' => $name, 'date' => Format::day((string) $facts['securityUntil'])]),
            };
        }

        $unsupported = 0;

        foreach (['Laravel' => $laravel, 'PHP' => $php] as $label => $facts) {
            foreach ((array) ($facts['unsupported'] ?? []) as $version => $days) {
                $unsupported += (int) $days;
                $lines[] = $this->c('support.unsupported_days', (int) $days, ['what' => $label.' '.$version]);
            }
        }

        $good = $unsupported === 0 && ($laravel === null || $laravel['supported']) && ($php === null || $php['supported']);

        if ($good && $laravel !== null) {
            $lines[] = $this->t('support.always');
        }

        return new Slide('security-support', 'big-number', $good ? Slide::PUBLIC : Slide::PRIVATE, $this->t('support.title'), $lines, [
            'laravel' => $laravel === null ? null : ['major' => $laravel['major'], 'securityUntil' => $laravel['securityUntil'], 'supported' => $laravel['supported']],
            'php' => $php === null ? null : ['version' => $php['version'], 'source' => $php['source'], 'securityUntil' => $php['securityUntil'], 'supported' => $php['supported']],
            'next' => $next === null ? null : ['name' => $nextName, 'date' => $next['date']],
            'nextDays' => $next === null ? null : $this->number((int) $next['days']),
            'unsupportedDays' => $this->number($unsupported),
        ]);
    }

    /**
     * @param  array<string, mixed>  $security
     * @param  array<string, mixed>  $npm
     */
    private function securityOpen(array $security, array $npm = []): ?Slide
    {
        $open = [...$this->openExposures($security), ...$this->openExposures($npm, 'npm')];

        if ($open === []) {
            return null;
        }

        $lines = [$this->c('security.open', count($open))];

        foreach (array_slice($open, 0, 10) as $exposure) {
            $advisory = (array) $exposure['advisory'];
            $lines[] = $this->t('security.open_item', [
                'package' => (string) $exposure['package'],
                'version' => Version::pretty((string) ($exposure['current'] ?? $exposure['versions'][count($exposure['versions']) - 1] ?? '')),
                'title' => (string) $advisory['title'],
                'severity' => (string) ($advisory['severity'] ?? 'unknown severity'),
                'date' => $advisory['published'] !== null ? Format::day((string) $advisory['published']) : '?',
            ]);
        }

        if (count($open) > 10) {
            $lines[] = $this->t('security.open_more', ['n' => (string) (count($open) - 10)]);
        }

        return new Slide('security-open', 'list', Slide::PRIVATE, $this->t('security.open_title'), $lines, [
            'open' => array_map(static fn (array $exposure): array => [
                'ecosystem' => $exposure['ecosystem'],
                'package' => $exposure['package'],
                'version' => $exposure['current'] ?? null,
                'advisory' => $exposure['advisory']['id'],
                'cve' => $exposure['advisory']['cve'],
                'ghsa' => $exposure['advisory']['ghsa'],
                'severity' => $exposure['advisory']['severity'],
                'published' => $exposure['advisory']['published'],
                'link' => $exposure['advisory']['link'],
                'fixedIn' => $exposure['fixedIn'] ?? null,
                'daysOpen' => $exposure['daysOpen'],
            ], $open),
        ]);
    }

    /**
     * @param  array<string, mixed>  $security
     * @param  array<string, mixed>  $npm
     */
    private function supplyChainReview(array $security, array $npm = []): ?Slide
    {
        $lines = [];
        $signals = [];

        foreach (['composer' => $security, 'npm' => $npm] as $ecosystem => $section) {
            foreach ((array) ($section['signals'] ?? []) as $signal) {
                if (! is_array($signal)) {
                    continue;
                }

                $line = match ($signal['type'] ?? null) {
                    'plugins-all' => $this->t('supply.plugins_all'),
                    'plugin' => $signal['date'] !== null
                        ? $this->t('supply.plugin', ['plugin' => (string) $signal['plugin'], 'date' => Format::day((string) $signal['date'])])
                        : $this->t('supply.plugin_undated', ['plugin' => (string) $signal['plugin']]),
                    'minimum-stability' => $this->t('supply.stability'),
                    'secure-http' => $this->t('supply.secure_http'),
                    'vcs-source' => $this->t('supply.vcs', ['package' => (string) $signal['package'], 'source' => (string) $signal['source']]),
                    'install-script' => $signal['date'] !== null
                        ? $this->t('supply.install_script', ['package' => (string) $signal['package'], 'version' => (string) $signal['version'], 'date' => Format::day((string) $signal['date'])])
                        : $this->t('supply.install_script_undated', ['package' => (string) $signal['package'], 'version' => (string) $signal['version']]),
                    'source' => $this->t('supply.npm_source', ['package' => (string) $signal['package'], 'version' => (string) $signal['version'], 'host' => (string) $signal['host']]),
                    'no-integrity' => $this->t('supply.no_integrity', ['package' => (string) $signal['package'], 'version' => (string) $signal['version']]),
                    default => null,
                };

                if ($line !== null) {
                    $lines[] = $line;
                    $signals[] = $signal + ['ecosystem' => $ecosystem];
                }
            }
        }

        if ($lines === []) {
            return null;
        }

        return new Slide('supply-chain-review', 'list', Slide::PRIVATE, $this->t('supply.title'), $lines, [
            'signals' => $signals,
        ]);
    }

    /**
     * What to do about malicious packages, open vulnerabilities and
     * unsupported versions. Wrapped only suggests; it never runs these
     * commands.
     *
     * @param  array<string, mixed>  $security
     * @param  array<string, mixed>  $support
     * @param  array<string, mixed>  $npm
     * @param  array<string, mixed>  $secrets
     * @param  array<string, mixed>  $code
     * @param  array<string, mixed>  $crypto
     * @param  array<string, mixed>  $sensitive
     * @param  array<string, mixed>  $db
     */
    private function resolutions(array $security, array $support, array $npm = [], array $secrets = [], array $code = [], array $crypto = [], array $sensitive = [], array $db = []): ?Slide
    {
        $items = [];

        if ((array) ($npm['malicious'] ?? []) !== []) {
            $items[] = ['type' => 'malicious', 'line' => $this->t('resolutions.malicious')];
        }

        $found = array_values(array_filter((array) ($secrets['findings'] ?? []), 'is_array'));

        if ($found !== []) {
            $names = array_values(array_unique(array_map(static fn (array $finding): string => (string) $finding['name'], array_filter($found, static fn (array $finding): bool => $finding['kind'] === 'secret'))));

            if ($names !== []) {
                $items[] = ['type' => 'rotate', 'rules' => array_values(array_unique(array_column($found, 'rule'))), 'line' => $this->t('resolutions.rotate', ['list' => implode(', ', $names)])];
            }

            if (in_array('laravel-app-key', array_column($found, 'rule'), true)) {
                $items[] = ['type' => 'app-key', 'command' => 'php artisan key:generate', 'line' => $this->t('resolutions.app_key')];
            }

            $files = array_filter($found, static fn (array $finding): bool => $finding['kind'] === 'file' && $finding['inHead']);

            if ($files !== []) {
                $items[] = ['type' => 'untrack', 'command' => 'git rm --cached <file>', 'line' => $this->t('resolutions.untrack')];
            }

            $items[] = ['type' => 'env', 'line' => $this->t('resolutions.env')];
            $items[] = ['type' => 'history', 'line' => $this->t('resolutions.history')];
            $items[] = ['type' => 'recheck', 'command' => 'php artisan wrapped --only=secrets --fresh', 'line' => $this->t('resolutions.recheck')];
        }

        foreach (['composer' => $security, 'npm' => $npm] as $ecosystem => $section) {
            $byPackage = [];

            foreach ($this->openExposures($section, $ecosystem) as $exposure) {
                $byPackage[(string) $exposure['package']][] = $exposure;
            }

            if ($byPackage === []) {
                continue;
            }

            $updates = 0;

            foreach ($byPackage as $package => $exposures) {
                $item = $this->update($ecosystem, $package, $exposures);
                $updates += $item['type'] === 'update' ? 1 : 0;
                $items[] = $item;
            }

            if ($ecosystem === 'npm' && $updates > 0) {
                $items[] = ['type' => 'nested', 'ecosystem' => 'npm', 'command' => 'npm audit fix', 'line' => $this->t('resolutions.npm_nested')];
            }

            $items[] = $ecosystem === 'npm'
                ? ['type' => 'check', 'ecosystem' => 'npm', 'command' => 'npm audit', 'line' => $this->t('resolutions.npm_audit')]
                : ['type' => 'check', 'ecosystem' => 'composer', 'command' => 'composer audit', 'line' => $this->t('resolutions.audit')];
        }

        $openByCheck = (array) ($code['summary']['openByCheck'] ?? []);

        foreach (CodeScanner::checks() as $check) {
            if ((int) ($openByCheck[$check->id()] ?? 0) > 0) {
                $items[] = ['type' => 'code', 'check' => $check->id(), 'line' => $this->t('resolutions.code', ['what' => $this->c('code.checks.'.$check->id(), (int) $openByCheck[$check->id()]), 'fix' => $check->fixSteps()[0] ?? ''])];
            }
        }

        if ($openByCheck !== []) {
            $items[] = ['type' => 'code-ignore', 'line' => $this->t('resolutions.code_ignore')];
        }

        array_push($items, ...$this->cryptoResolutions($crypto));
        array_push($items, ...$this->sensitiveResolutions($sensitive));
        array_push($items, ...$this->dbResolutions($db));

        $laravel = is_array($support['laravel'] ?? null) ? $support['laravel'] : null;

        if ($laravel !== null && ! $laravel['supported']) {
            $target = (int) $laravel['major'] + 1;
            $url = sprintf('https://laravel.com/docs/%d.x/upgrade', $target);
            $items[] = ['type' => 'laravel', 'to' => $target, 'guide' => $url, 'line' => $this->t('resolutions.laravel', ['major' => (string) $laravel['major'], 'next' => (string) $target, 'url' => $url])];
        }

        $php = is_array($support['php'] ?? null) ? $support['php'] : null;

        if ($php !== null && ! $php['supported']) {
            $items[] = ['type' => 'php', 'guide' => 'https://www.php.net/supported-versions.php', 'line' => $this->t('resolutions.php', ['version' => (string) $php['version']])];
        }

        if ($items === []) {
            return null;
        }

        return new Slide('resolutions', 'list', Slide::PRIVATE, $this->t('resolutions.title'), array_column($items, 'line'), [
            'items' => array_map(static function (array $item): array {
                unset($item['line']);

                return $item;
            }, $items),
        ]);
    }

    /**
     * The update that fixes every open advisory of one package.
     *
     * @param  list<array<string, mixed>>  $exposures
     * @return array<string, mixed>
     */
    private function update(string $ecosystem, string $package, array $exposures): array
    {
        $current = (string) ($exposures[0]['current'] ?? '');
        $fixes = array_values(array_filter(array_map(static fn (array $exposure): ?string => $exposure['fixedIn'] ?? null, $exposures)));
        $fix = count($fixes) === count($exposures) ? ComposerVersions::highest($fixes) : null;

        if ($fix === null) {
            return ['type' => 'no-fix', 'ecosystem' => $ecosystem, 'package' => $package, 'line' => $this->c('resolutions.no_fix', count($exposures), ['package' => $package])];
        }

        $major = Version::major($current) !== null && Version::major($fix) !== null && Version::major($fix) > Version::major($current);
        $command = match (true) {
            $ecosystem === 'composer' => 'composer update '.$package.' --with-dependencies',
            // npm update stays inside the range in package.json; a new major needs install.
            $major => 'npm install '.$package.'@^'.Version::major($fix),
            default => 'npm update '.$package,
        };

        $item = [
            'type' => 'update',
            'ecosystem' => $ecosystem,
            'package' => $package,
            'from' => Version::pretty($current),
            'to' => $fix,
            'command' => $command,
            'line' => $this->t('resolutions.update', ['package' => $package, 'version' => $fix, 'command' => $command]),
        ];

        if ($major) {
            $item['guide'] = $package === 'laravel/framework' ? sprintf('https://laravel.com/docs/%d.x/upgrade', (int) Version::major($fix)) : null;
            $item['line'] .= ' '.($item['guide'] !== null
                ? $this->t('resolutions.guide', ['url' => (string) $item['guide']])
                : $this->t('resolutions.major'));
        }

        return $item;
    }

    /**
     * The latest exposures that are still open, most severe first.
     *
     * @param  array<string, mixed>  $security
     * @return list<array<string, mixed>>
     */
    private function openExposures(array $security, string $ecosystem = 'composer'): array
    {
        $open = array_map(static fn (array $exposure): array => $exposure + ['ecosystem' => $ecosystem], array_values(array_filter(
            ExposureCalculator::latest(array_values(array_filter((array) ($security['exposures'] ?? []), 'is_array'))),
            static fn (array $exposure): bool => ($exposure['status'] ?? null) === ExposureCalculator::OPEN
        )));
        $rank = array_flip(['critical', 'high', 'medium', 'low']);

        usort($open, static fn (array $a, array $b): int => [
            $rank[$a['advisory']['severity'] ?? ''] ?? 9, $a['package'], (string) $a['advisory']['published'],
        ] <=> [
            $rank[$b['advisory']['severity'] ?? ''] ?? 9, $b['package'], (string) $b['advisory']['published'],
        ]);

        return $open;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function people(array $activity): ?Slide
    {
        $people = is_array($activity['peopleList'] ?? null) ? $activity['peopleList'] : [];

        if ($people === [] || $this->hide->has(Hide::PEOPLE)) {
            return null;
        }

        $lines = [];

        foreach (array_slice($people, 0, (int) ($this->thresholds['people_list'] ?? 5)) as $person) {
            $lines[] = $this->c('people.item', (int) $person['commits'], ['name' => (string) $person['name']]);
        }

        return new Slide('people', 'list', Slide::PRIVATE, $this->t('people.title'), $lines, ['people' => $people]);
    }

    /**
     * @param  array<string, mixed>  $activity
     * @param  array<string, mixed>  $codebase
     * @param  array<string, mixed>  $security
     * @param  array<string, mixed>  $support
     * @param  array<string, mixed>  $npm
     * @param  array<string, mixed>  $secrets
     * @param  array<string, mixed>  $code
     * @param  array<string, mixed>  $crypto
     * @param  array<string, mixed>  $sensitive
     * @param  array<string, mixed>  $db
     * @return list<array{id: string, name: string, text: string, value: float|int}>
     */
    private function badges(array $activity, array $codebase, array $security = [], array $support = [], array $npm = [], array $secrets = [], array $code = [], array $crypto = [], array $sensitive = [], array $db = []): array
    {
        $commits = (int) ($activity['commits'] ?? 0);

        if ($commits === 0) {
            return [];
        }

        $heatmap = (array) ($activity['heatmap'] ?? []);
        $night = 0;

        foreach ($heatmap as $hours) {
            foreach (self::NIGHT_HOURS as $hour) {
                $night += (int) ($hours[$hour] ?? 0);
            }
        }

        $tests = (array) ($codebase['tests'] ?? []);
        $todos = (array) ($codebase['todos'] ?? []);

        $metrics = [
            'commits' => $commits,
            'night_share' => $night / $commits,
            'weekend_share' => (int) ($activity['weekends'] ?? 0) / $commits,
            'streak_days' => (int) ($activity['streak']['days'] ?? 0),
            'migrations_built' => (int) ($codebase['built']['migrations'] ?? 0),
            'tests_added' => max(0, (int) ($tests['end'] ?? 0) - (int) ($tests['start'] ?? 0)),
            'todos_removed' => max(0, (int) ($todos['start'] ?? 0) - (int) ($todos['end'] ?? 0)),
            'ai_share' => (float) ($activity['ai']['share'] ?? 0),
            // The same Composer and npm patches as the "Vulnerabilities patched" slide.
            'fast_patches' => (int) $this->patchedSummary($security, $npm)['summary']['fastPatches'],
            'patched_before' => (int) $this->patchedSummary($security, $npm)['summary']['patchedBefore'],
            // 1 only when the support slide is good news.
            'supported_share' => $this->alwaysSupported($support) ? 1.0 : 0.0,
            // The public supply chain slide with official registries only.
            'supply_chain_clean' => ($slide = $this->supplyChain($npm)) !== null && ($slide->values['officialOnly'] ?? false) ? 1.0 : 0.0,
            'secrets_clean' => $this->secretsClean($secrets) !== null ? 1.0 : 0.0,
            'code_fixed' => (int) ($code['summary']['fixed'] ?? 0),
            'long_term_safe' => $this->quantumSensitive($db) !== null ? 1.0 : 0.0,
            'data_guardian' => $this->sensitiveMap($sensitive, $db) !== null ? 1.0 : 0.0,
            'privacy_shipped' => count($this->privacyShipped($sensitive)->lines ?? []),
            'quantum_aware' => $this->quantum($crypto, false) ? 1.0 : 0.0,
            'quantum_ready' => $this->quantum($crypto, true) ? 1.0 : 0.0,
            'injections_fixed' => (int) ($code['summary']['fixedByCheck']['sql-injection-raw'] ?? 0) + (int) ($code['summary']['fixedByCheck']['command-injection'] ?? 0),
        ];

        $badges = [];

        foreach ($this->badges->earned($metrics) as $badge) {
            $value = is_float($badge['value']) && $badge['value'] <= 1 && str_ends_with($badge['metric'], '_share')
                ? Format::percent($badge['value'])
                : $this->n((int) $badge['value']);

            $badges[] = [
                'id' => $badge['id'],
                'name' => $badge['name'],
                'text' => $this->t('badge.'.$badge['id'], ['value' => $value]),
                'value' => $badge['value'],
            ];
        }

        return $badges;
    }

    /**
     * @param  array<string, mixed>  $support
     */
    private function alwaysSupported(array $support): bool
    {
        $laravel = is_array($support['laravel'] ?? null) ? $support['laravel'] : null;
        $php = is_array($support['php'] ?? null) ? $support['php'] : null;

        return $laravel !== null
            && $laravel['status'] === 'known' && $laravel['supported'] && (int) $laravel['unsupportedDays'] === 0
            && ($php === null || ($php['supported'] && (int) ($php['unsupportedDays'] ?? 0) === 0));
    }

    /**
     * The big number of a slide, from values that already respect --hide.
     */
    private function headline(Slide $slide): ?string
    {
        $values = $slide->values;
        $number = static fn (mixed $value): string => is_numeric($value) ? Format::number((int) $value) : (string) $value;

        return match ($slide->id) {
            'commits' => $number($values['commits'] ?? 0),
            'streak' => $this->c('commits.days', (int) ($values['days'] ?? 0)),
            'lines' => '+'.$number($values['added'] ?? 0),
            'hotspot' => $number($values['commits'] ?? 0).'×',
            'birthday' => isset($values['date']) ? substr((string) $values['date'], 0, 4) : null,
            'ai' => Format::percent((float) ($values['share'] ?? 0)),
            'bots' => $number($values['commits'] ?? 0),
            'laravel' => isset($values['end']) ? (string) $values['end'] : null,
            'tests' => $number($values['end'] ?? 0),
            'todos' => $number($values['end'] ?? 0),
            'security-patched' => $number($values['patched'] ?? 0),
            'supply-chain' => $number($values['versions'] ?? 0),
            'secrets-clean' => '0',
            'code-fixed' => $number($values['fixed'] ?? 0),
            'sensitive-map' => '100%',
            'db-encryption' => isset($values['share']) ? Format::share((float) $values['share']) : null,
            'security-support' => isset($values['nextDays']) ? $this->c('commits.days', (int) $values['nextDays']) : null,
            default => null,
        };
    }

    private function years(string $from, string $to): int
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, new DateTimeZone('UTC'));
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, new DateTimeZone('UTC'));

        if ($start === false || $end === false || $start > $end) {
            return 0;
        }

        return (int) $start->diff($end)->y;
    }

    /**
     * A number for reading; about two digits when numbers are hidden.
     */
    private function n(int $value): string
    {
        if (! $this->hide->has(Hide::NUMBERS) || $value < 10) {
            return Format::number($value);
        }

        return '~'.Format::number($this->rounded($value));
    }

    /**
     * A number for values; rounded the same way when numbers are hidden.
     */
    private function number(int $value): int
    {
        return $this->hide->has(Hide::NUMBERS) && $value >= 10 ? $this->rounded($value) : $value;
    }

    private function rounded(int $value): int
    {
        $magnitude = 10 ** max(0, (int) floor(log10($value)) - 1);

        return (int) (round($value / $magnitude) * $magnitude);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        $line = $this->translator->get('wrapped::story.'.$key, $replace);

        return is_string($line) ? $line : $key;
    }

    /**
     * Picks the plural form by $count; ":n" is the formatted number.
     *
     * @param  array<string, string>  $replace
     */
    private function c(string $key, int $count, array $replace = []): string
    {
        return $this->translator->choice('wrapped::story.'.$key, $count, $replace + ['n' => $this->n($count)]);
    }
}
