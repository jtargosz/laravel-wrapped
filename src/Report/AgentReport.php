<?php

namespace Jtargosz\Wrapped\Report;

use Illuminate\Contracts\Translation\Translator;
use Jtargosz\Wrapped\Code\CodeScanner;
use Jtargosz\Wrapped\Console\Format;
use Jtargosz\Wrapped\Sections\CryptoSection;
use Jtargosz\Wrapped\Sections\DbEncryptionSection;
use Jtargosz\Wrapped\Sections\NpmSecuritySection;
use Jtargosz\Wrapped\Sections\SensitiveDataSection;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Story;

/**
 * The private story as a to-do list for an AI agent (--format=agent):
 * every fix has the place, the reason, the steps, a check command and
 * what needs the user's consent or a person.
 *
 * The order is by weight: malicious packages, secrets, high and critical
 * advisories, code risks, sensitive data, unsupported Laravel or PHP, other
 * advisories, cryptography. The commands for updates come from the
 * "What to do next" slide, so both say the same.
 *
 * No value of a secret or a database row exists in the snapshot, so none
 * can be printed: secrets are named by rule, file and fingerprint, and the
 * database by row counts.
 */
final class AgentReport
{
    /** Fixes listed in full; the rest are counted. */
    private const LIMIT = 40;

    /** Places listed per fix. */
    private const PLACES = 10;

    private const SEVERITY = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    public function __construct(private Translator $translator) {}

    /**
     * @param  Story  $story  the private story: its resolutions carry the update commands
     * @return list<array{id: string, group: string, severity: string, title: string, where: list<string>, why: string, steps: list<string>, person: string|null, ask: string|null, check: list<string>}>
     */
    public function fixes(Story $story, Snapshot $snapshot): array
    {
        $items = (array) ($story->slide('resolutions')->values['items'] ?? []);
        $security = $snapshot->data('composer-security');
        $npm = $snapshot->data(NpmSecuritySection::ID);
        $advisories = [...$this->advisories($security, 'composer', $items), ...$this->advisories($npm, 'npm', $items)];
        $urgent = array_values(array_filter($advisories, static fn (array $fix): bool => in_array($fix['severity'], ['critical', 'high'], true)));
        $other = array_values(array_filter($advisories, static fn (array $fix): bool => ! in_array($fix['severity'], ['critical', 'high'], true)));

        return [
            ...$this->malicious($npm),
            ...$this->secrets($snapshot->data('secrets')),
            ...$urgent,
            ...$this->codeRisks($snapshot->data('code-security')),
            ...$this->sensitive($snapshot->data(SensitiveDataSection::ID), $snapshot->data(DbEncryptionSection::ID), $items),
            ...$this->support($snapshot->data('support'), $items),
            ...$other,
            ...$this->crypto($snapshot->data(CryptoSection::ID)),
        ];
    }

    public function render(Story $story, Snapshot $snapshot): string
    {
        $fixes = $this->fixes($story, $snapshot);
        $period = is_array($story->meta['period'] ?? null) ? $story->meta['period'] : [];
        $tool = is_array($story->meta['tool'] ?? null) ? $story->meta['tool'] : [];
        $out = [
            '# '.$this->t('title', ['project' => $this->clean((string) ($story->meta['project'] ?? '')), 'period' => (string) ($period['label'] ?? '')]),
            '',
            $this->t('intro', [
                'tool' => (string) ($tool['name'] ?? 'jtargosz/laravel-wrapped'),
                'version' => (string) ($tool['version'] ?? ''),
                'generated' => (string) ($story->meta['generatedAt'] ?? ''),
            ]),
        ];

        if (($snapshot->meta['demo'] ?? false) === true) {
            $out[] = '';
            $out[] = '> '.$this->t('demo');
        }

        $out[] = '';
        $out[] = '## '.$this->t('rules_title');
        $out[] = '';

        foreach ((array) $this->translator->get('wrapped::agent.rules') as $rule) {
            $out[] = '- '.$rule;
        }

        $unchecked = $this->unchecked($snapshot);

        if ($unchecked !== []) {
            $out[] = '';
            $out[] = '## '.$this->t('unchecked_title');
            $out[] = '';
            $out[] = $this->t('unchecked_intro');
            $out[] = '';

            foreach ($unchecked as $line) {
                $out[] = '- '.$line;
            }
        }

        $out[] = '';

        if ($fixes === []) {
            $out[] = '## '.$this->t('none_title');
            $out[] = '';
            $out[] = $this->t('none');

            return implode("\n", $out)."\n";
        }

        $out[] = '## '.$this->t('fixes_title');
        $out[] = '';
        $out[] = $this->translator->choice('wrapped::agent.count', count($fixes), ['n' => (string) count($fixes)]);

        foreach (array_slice($fixes, 0, self::LIMIT) as $index => $fix) {
            array_push($out, '', ...$this->fix($index + 1, $fix));
        }

        if (count($fixes) > self::LIMIT) {
            $out[] = '';
            $out[] = $this->t('more', ['n' => (string) (count($fixes) - self::LIMIT)]);
        }

        $out[] = '';
        $out[] = $this->t('rerun');

        return implode("\n", $out)."\n";
    }

    /**
     * @param  array{id: string, group: string, severity: string, title: string, where: list<string>, why: string, steps: list<string>, person: string|null, ask: string|null, check: list<string>}  $fix
     * @return list<string>
     */
    private function fix(int $number, array $fix): array
    {
        $out = [
            sprintf('### %d. %s', $number, $fix['title']),
            '',
            sprintf('- %s: %s', $this->t('severity'), $fix['severity']),
        ];

        if ($fix['where'] !== []) {
            $out[] = sprintf('- %s:', $this->t('where'));

            foreach (array_slice($fix['where'], 0, self::PLACES) as $place) {
                $out[] = '  - '.$place;
            }

            if (count($fix['where']) > self::PLACES) {
                $out[] = '  - '.$this->t('more', ['n' => (string) (count($fix['where']) - self::PLACES)]);
            }
        }

        if ($fix['why'] !== '') {
            $out[] = sprintf('- %s: %s', $this->t('why'), $fix['why']);
        }

        if ($fix['steps'] !== []) {
            $out[] = sprintf('- %s:', $this->t('steps'));

            foreach ($fix['steps'] as $step => $text) {
                $out[] = sprintf('  %d. %s', $step + 1, $text);
            }
        }

        if ($fix['person'] !== null) {
            $out[] = sprintf('- %s: %s', $this->t('person'), $fix['person']);
        }

        if ($fix['ask'] !== null) {
            $out[] = sprintf('- %s: %s', $this->t('ask'), $fix['ask']);
        }

        if ($fix['check'] !== []) {
            $out[] = sprintf('- %s: %s', $this->t('check'), implode(', then ', array_map(static fn (string $command): string => '`'.$command.'`', $fix['check'])));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $npm
     * @return list<array<string, mixed>>
     */
    private function malicious(array $npm): array
    {
        $fixes = [];

        foreach (ExposureCalculator::latest(array_values(array_filter((array) ($npm['malicious'] ?? []), 'is_array'))) as $exposure) {
            $package = $this->clean((string) $exposure['package']);
            $still = $exposure['end'] === null;
            $replace = [
                'package' => $package,
                'versions' => $this->clean(implode(', ', (array) $exposure['versions'])),
                'from' => Format::day((string) $exposure['start']),
                'to' => $still ? '' : Format::day((string) $exposure['end']),
                'id' => $this->clean((string) $exposure['advisory']['id']),
            ];

            $fixes[] = $this->make(
                'malicious:'.$package,
                'malicious',
                'critical',
                $this->t($still ? 'malicious.title' : 'malicious.title_was', $replace),
                [$this->span($this->t($still ? 'malicious.where' : 'malicious.where_was', $replace))],
                $this->t('malicious.why', $replace),
                $still ? [$this->t('malicious.remove', $replace), $this->t('malicious.install')] : [$this->t('malicious.gone')],
                $this->t('malicious.person'),
                null,
                ['php artisan wrapped --only=npm-security', 'npm ls '.$package],
            );
        }

        return $fixes;
    }

    /**
     * @param  array<string, mixed>  $secrets
     * @return list<array<string, mixed>>
     */
    private function secrets(array $secrets): array
    {
        $fixes = [];
        $findings = array_values(array_filter((array) ($secrets['findings'] ?? []), 'is_array'));

        // Still in HEAD first: that is where a fix in the code helps.
        usort($findings, static fn (array $a, array $b): int => [! $a['inHead'], $a['kind'], (string) $a['file']] <=> [! $b['inHead'], $b['kind'], (string) $b['file']]);

        // A key inside a tracked .env leaves Git with the file; "move it to .env" would be wrong there.
        $trackedFiles = [];

        foreach ($findings as $finding) {
            if ($finding['kind'] === 'file' && $finding['inHead']) {
                $trackedFiles[(string) ($finding['headFile'] ?? $finding['file'])] = true;
            }
        }

        foreach ($findings as $finding) {
            $inHead = (bool) $finding['inHead'];
            $file = $this->clean((string) ($inHead ? ($finding['headFile'] ?? $finding['file']) : $finding['file']));
            $line = $inHead ? ($finding['headLine'] ?? null) : $finding['line'];
            $replace = [
                'name' => $this->clean((string) $finding['name']),
                'file' => $file,
                'place' => '`'.$file.($line !== null ? ':'.$line : '').'`',
                'date' => $finding['date'] !== null ? Format::day((string) $finding['date']) : '',
                'commit' => substr((string) $finding['commit'], 0, 7),
                'fingerprint' => (string) $finding['fingerprint'],
            ];
            $isFile = $finding['kind'] === 'file';
            $inTrackedFile = ! $isFile && $inHead && isset($trackedFiles[(string) ($finding['headFile'] ?? $finding['file'])]);
            $steps = match (true) {
                $isFile && $inHead => [$this->t('secrets.untrack', $replace), $this->t('secrets.commit')],
                $inTrackedFile => [$this->t('secrets.in_file', $replace)],
                $inHead => [$this->t('secrets.move'), $this->t('secrets.commit')],
                default => [],
            };
            $steps[] = $this->t('secrets.ignore', $replace);

            $fixes[] = $this->make(
                'secret:'.$finding['fingerprint'],
                'secrets',
                $inHead ? 'critical' : 'high',
                match (true) {
                    $isFile && $inHead => $this->t('secrets.title_file', $replace),
                    $inTrackedFile => $this->t('secrets.title_in_file', $replace),
                    $inHead => $this->t('secrets.title_code', $replace),
                    default => $this->t('secrets.title_history', $replace),
                },
                [$this->t($finding['commit'] === null ? 'secrets.where_head' : 'secrets.where', $replace)],
                $isFile ? $this->t('secrets.why_file', $replace).' '.$this->t('secrets.why') : $this->t('secrets.why'),
                $steps,
                match (true) {
                    $finding['rule'] === 'laravel-app-key' => $this->t('secrets.person_app_key'),
                    $isFile => $this->t('secrets.person_file'),
                    default => $this->t('secrets.person'),
                },
                null,
                ['php artisan wrapped --only=secrets'],
            );
        }

        return $fixes;
    }

    /**
     * One fix per package with open advisories, most severe first.
     *
     * @param  array<string, mixed>  $section
     * @param  array<int|string, mixed>  $items  the resolution items of the story
     * @return list<array<string, mixed>>
     */
    private function advisories(array $section, string $ecosystem, array $items): array
    {
        $open = array_values(array_filter(
            ExposureCalculator::latest(array_values(array_filter((array) ($section['exposures'] ?? []), 'is_array'))),
            static fn (array $exposure): bool => ($exposure['status'] ?? null) === ExposureCalculator::OPEN
        ));
        $byPackage = [];

        foreach ($open as $exposure) {
            $byPackage[(string) $exposure['package']][] = $exposure;
        }

        $lock = $ecosystem === 'npm' ? 'package-lock.json' : 'composer.lock';
        $fixes = [];

        foreach ($byPackage as $package => $exposures) {
            $severity = 'low';

            foreach ($exposures as $exposure) {
                $level = (string) ($exposure['advisory']['severity'] ?? 'low');
                $severity = (self::SEVERITY[$level] ?? 3) < self::SEVERITY[$severity] ? $level : $severity;
            }

            $item = $this->item($items, static fn (array $item): bool => in_array($item['type'] ?? null, ['update', 'no-fix'], true)
                && ($item['ecosystem'] ?? null) === $ecosystem && ($item['package'] ?? null) === $package);
            $name = $this->clean($package);
            $why = implode(' ', array_map(fn (array $exposure): string => $this->t('advisories.advisory', [
                'id' => $this->clean((string) $exposure['advisory']['id']),
                'severity' => (string) ($exposure['advisory']['severity'] ?? '?'),
                'title' => $this->clean((string) ($exposure['advisory']['title'] ?? '')),
            ]).'.', $exposures));
            $check = $ecosystem === 'npm'
                ? ['npm audit', 'php artisan wrapped --only=npm-security']
                : ['composer audit --locked', 'php artisan wrapped --only=composer-security'];

            if (($item['type'] ?? null) === 'update') {
                $steps = [$this->span((string) $item['command'])];
                $ask = null;

                if (array_key_exists('guide', $item)) {
                    $steps[] = $this->t('advisories.major');
                    $ask = $this->t('support.ask');

                    if ($item['guide'] !== null) {
                        $steps[] = $this->t('advisories.guide', ['url' => (string) $item['guide']]);
                    }
                }

                if ($ecosystem === 'npm') {
                    $steps[] = $this->t('advisories.nested');
                }

                $steps[] = $this->t('advisories.tests');
                $title = $this->t('advisories.title', ['package' => $name, 'version' => (string) $item['to']]);
            } else {
                $steps = [$this->t('advisories.no_fix')];
                $ask = $this->t('advisories.no_fix_ask');
                $title = $this->t('advisories.title_no_fix', ['package' => $name]);
            }

            $fixes[] = $this->make(
                'advisory:'.$ecosystem.':'.$package,
                'advisories',
                $severity,
                $title,
                [$this->span($this->t('advisories.where', ['lock' => $lock, 'package' => $name, 'version' => $this->clean((string) ($exposures[0]['current'] ?? ''))]))],
                $why,
                $steps,
                null,
                $ask,
                $check,
            );
        }

        usort($fixes, static fn (array $a, array $b): int => (self::SEVERITY[$a['severity']] ?? 3) <=> (self::SEVERITY[$b['severity']] ?? 3));

        return $fixes;
    }

    /**
     * @param  array<string, mixed>  $code
     * @return list<array<string, mixed>>
     */
    private function codeRisks(array $code): array
    {
        $open = array_values(array_filter((array) ($code['open'] ?? []), 'is_array'));
        $fixes = [];

        foreach (CodeScanner::checks() as $check) {
            $issues = array_values(array_filter($open, static fn (array $issue): bool => $issue['check'] === $check->id()));

            if ($issues === []) {
                continue;
            }

            $where = array_map(function (array $issue): string {
                $agents = implode(', ', array_map(fn (mixed $agent): string => $this->clean((string) $agent), (array) ($issue['agents'] ?? [])));

                return $this->t(($issue['new'] ?? false) === true ? 'code.item_new' : 'code.item', [
                    'place' => $this->span($this->clean((string) $issue['file']).($issue['line'] !== null ? ':'.$issue['line'] : '')),
                    'message' => $this->clean((string) $issue['message']),
                    'agents' => $agents !== '' ? $this->t('code.agents', ['agents' => $agents]) : '',
                ]);
            }, $issues);

            // Two calls on one line (DB::raw() twice in Firefly III) are one place to fix.
            $where = array_map(fn (string $line, int $times): string => $times > 1 ? $this->t('code.times', ['line' => $line, 'n' => (string) $times]) : $line, array_keys(array_count_values($where)), array_count_values($where));
            $helpers = $check->id() === 'blade-unescaped-output' && count($issues) > self::PLACES ? $this->helpers($issues) : [];

            $fixes[] = $this->make(
                'code:'.$check->id(),
                'code',
                $check->severity(),
                $this->t('code.title', ['what' => $this->translator->choice('wrapped::story.code.checks.'.$check->id(), count($issues), ['n' => Format::number(count($issues))])]),
                $where,
                $check->why(),
                [
                    ...($helpers !== [] ? [$this->t('code.helpers', ['list' => implode(', ', $helpers)])] : []),
                    ...$check->fixSteps(),
                    $this->t('code.ignore', ['check' => $check->id()]),
                ],
                null,
                null,
                ['php artisan wrapped --only=code-security'],
            );
        }

        return $fixes;
    }

    /**
     * The functions and static methods most {!! !!} findings call, with
     * counts: "`format_amount_by_symbol()` 241, `ExpandedForm::*()` 180".
     * In a large app a few helpers make most of them, and the team decides
     * per helper whether it escapes what it prints.
     *
     * @param  list<array<string, mixed>>  $issues
     * @return list<string>
     */
    private function helpers(array $issues): array
    {
        $counts = [];

        foreach ($issues as $issue) {
            if (preg_match('/^\{!!\s*\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)(::[A-Za-z_][A-Za-z0-9_]*)?\s*\(/', (string) $issue['message'], $match) === 1) {
                $name = $match[1].(isset($match[2]) ? '::*' : '').'()';
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }

        arsort($counts);
        $counts = array_filter($counts, static fn (int $count): bool => $count > 1);

        return array_map(fn (string $name, int $count): string => $this->span($this->clean($name)).' '.Format::number($count), array_keys(array_slice($counts, 0, 5, true)), array_slice($counts, 0, 5, true));
    }

    /**
     * @param  array<string, mixed>  $sensitive
     * @param  array<string, mixed>  $db
     * @param  array<int|string, mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function sensitive(array $sensitive, array $db, array $items): array
    {
        $fields = array_values(array_filter((array) ($sensitive['fields'] ?? []), 'is_array'));
        $names = (array) ($sensitive['categoryNames'] ?? []);
        $name = fn (array $field): string => $this->clean($field['table'].'.'.$field['column']);
        $place = fn (array $where): string => $this->span($this->clean((string) $where['file']).(($where['line'] ?? null) !== null ? ':'.$where['line'] : ''));
        $check = [$this->t('sensitive.check')];
        $fixes = [];

        $logged = array_values(array_filter($fields, static fn (array $field): bool => (array) ($field['logged'] ?? []) !== []));

        if ($logged !== []) {
            $where = [];

            foreach ($logged as $field) {
                foreach ((array) $field['logged'] as $at) {
                    $where[] = $place((array) $at).': '.$name($field);
                }
            }

            $fixes[] = $this->make('sensitive:logged', 'sensitive', 'high', $this->t('sensitive.logged_title'), $where, $this->t('sensitive.logged_why'), [$this->t('sensitive.logged_step')], null, null, $check);
        }

        $plaintext = array_values(array_filter($fields, static fn (array $field): bool => $field['status'] === SensitiveDataSection::PLAINTEXT));

        if ($plaintext !== []) {
            $where = [];
            $categories = [];
            $rows = [];

            foreach ((array) ($db['coverage'] ?? []) as $column) {
                if (is_array($column) && isset($column['rows'])) {
                    $rows[$column['table'].'.'.$column['column']] = (int) $column['rows'];
                }
            }

            foreach ($plaintext as $field) {
                $count = $rows[$field['table'].'.'.$field['column']] ?? null;
                $where[] = $name($field).' ('.$this->clean((string) ($names[$field['category']] ?? $field['category'])).')'
                    .(($field['migration'] ?? null) !== null ? ': '.$place(['file' => $field['migration'], 'line' => $field['line'] ?? null]) : '')
                    .(($field['modelFile'] ?? null) !== null ? ', model '.$this->span($this->clean((string) $field['modelFile'])) : '')
                    .($count !== null ? ', '.$this->translator->choice('wrapped::agent.sensitive.rows', $count, ['n' => Format::number($count)]) : '');
                $categories[] = (string) ($names[$field['category']] ?? $field['category']);
            }

            $fixes[] = $this->make(
                'sensitive:encrypt',
                'sensitive',
                'high',
                $this->t('sensitive.encrypt_title', ['list' => implode(', ', array_map($name, $plaintext))]),
                $where,
                $this->t('sensitive.encrypt_why', ['category' => $this->clean(implode(', ', array_values(array_unique($categories))))]),
                (array) $this->translator->get('wrapped::agent.sensitive.encrypt_steps'),
                null,
                $this->t('sensitive.encrypt_ask'),
                $check,
            );
        }

        foreach ($items as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'encrypt-rows') {
                continue;
            }

            $replace = ['field' => $this->clean((string) $item['field']), 'n' => Format::number((int) $item['rows'])];
            $steps = isset($item['code'])
                ? array_map(fn (string $step): string => str_replace(':code', $this->span((string) $item['code']), $step), (array) $this->translator->get('wrapped::agent.sensitive.rows_steps'))
                : array_map(static fn (string $step): string => str_replace(':cast', '`'.((string) ($item['cast'] ?? 'encrypted')).'`', $step), (array) $this->translator->get('wrapped::agent.sensitive.rows_steps_generic'));

            $fixes[] = $this->make(
                'sensitive:rows:'.$item['field'],
                'sensitive',
                'high',
                $this->t('sensitive.rows_title', $replace),
                [$this->t('sensitive.rows_where', $replace)],
                $this->t('sensitive.rows_why'),
                $steps,
                $this->t('sensitive.rows_person'),
                $this->t('sensitive.rows_ask'),
                $check,
            );
        }

        $noModel = array_values(array_filter($fields, static fn (array $field): bool => $field['status'] === SensitiveDataSection::NO_MODEL));

        if ($noModel !== []) {
            $list = implode(', ', array_map($name, $noModel));
            $fixes[] = $this->make('sensitive:readers', 'sensitive', 'medium', $this->t('sensitive.readers_title', ['list' => $list]), array_map($name, $noModel), $this->t('sensitive.readers_why'), [$this->t('sensitive.readers_step')], null, null, $check);
        }

        $byModel = [];

        foreach ($fields as $field) {
            if (($field['model'] ?? null) !== null) {
                $byModel[(string) $field['model']][] = $field;
            }
        }

        foreach ($byModel as $model => $modelFields) {
            $file = (string) ($modelFields[0]['modelFile'] ?? '');
            $visible = array_values(array_filter($modelFields, static fn (array $field): bool => ($field['hidden'] ?? null) === false && $field['status'] !== SensitiveDataSection::HASHED));

            if ($visible !== []) {
                $fixes[] = $this->make(
                    'sensitive:hidden:'.$model,
                    'sensitive',
                    'medium',
                    $this->t('sensitive.hidden_title', ['list' => $this->clean(implode(', ', array_column($visible, 'column'))), 'model' => $this->clean(class_basename($model))]),
                    $file !== '' ? [$this->span($this->clean($file))] : [],
                    $this->t('sensitive.hidden_why'),
                    [$this->t('sensitive.hidden_step')],
                    null,
                    $this->t('sensitive.hidden_ask'),
                    $check,
                );
            }

            $assigned = array_values(array_filter($modelFields, static fn (array $field): bool => (array) ($field['massAssigned'] ?? []) !== []));

            if ($assigned !== []) {
                $fixes[] = $this->make(
                    'sensitive:mass:'.$model,
                    'sensitive',
                    'medium',
                    $this->t('sensitive.mass_title', ['model' => $this->clean(class_basename($model))]),
                    array_values(array_unique(array_map($place, (array) $assigned[0]['massAssigned']))),
                    $this->t('sensitive.mass_why', ['list' => $this->clean(implode(', ', array_column($assigned, 'column')))]),
                    [$this->t('sensitive.mass_step')],
                    null,
                    null,
                    $check,
                );
            }
        }

        if (($db['transport']['status'] ?? null) === DbEncryptionSection::MIGRATE) {
            $fixes[] = $this->make('sensitive:db-tls', 'sensitive', 'medium', $this->t('sensitive.db_tls_title'), [], $this->t('sensitive.db_tls_why'), [$this->t('sensitive.db_tls_step')], null, $this->t('sensitive.db_tls_ask'), $check);
        }

        if (($db['backups']['status'] ?? null) === DbEncryptionSection::MIGRATE) {
            $fixes[] = $this->make('sensitive:backups', 'sensitive', 'medium', $this->t('sensitive.backups_title'), [], $this->t('sensitive.backups_why'), [$this->t('sensitive.backups_step')], null, null, $check);
        }

        $atRisk = array_filter((array) ($db['matrix'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['rest']['status'] ?? null) === DbEncryptionSection::MIGRATE);

        if ($atRisk !== [] && ! ($db['retention'] ?? false)) {
            $fixes[] = $this->make('sensitive:retention', 'sensitive', 'low', $this->t('sensitive.retention_title'), [], $this->t('sensitive.retention_why'), [$this->t('sensitive.retention_step')], null, $this->t('sensitive.retention_ask'), $check);
        }

        $hosts = array_map(fn (mixed $host): string => $this->clean((string) $host), (array) ($db['integrations']['hosts'] ?? []));

        if (($db['integrations']['status'] ?? null) === DbEncryptionSection::UNKNOWN && $hosts !== []) {
            $fixes[] = $this->make('sensitive:probe', 'sensitive', 'low', $this->t('sensitive.probe_title', ['hosts' => implode(', ', $hosts)]), [], $this->t('sensitive.probe_why'), [$this->t('sensitive.probe_step')], null, $this->t('sensitive.probe_ask'), []);
        }

        return $fixes;
    }

    /**
     * @param  array<string, mixed>  $support
     * @param  array<int|string, mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function support(array $support, array $items): array
    {
        $fixes = [];
        $laravel = is_array($support['laravel'] ?? null) ? $support['laravel'] : null;
        $item = $this->item($items, static fn (array $item): bool => ($item['type'] ?? null) === 'laravel');

        if ($laravel !== null && ! $laravel['supported'] && $item !== null) {
            $replace = [
                'major' => (string) $laravel['major'],
                'next' => (string) $item['to'],
                'version' => (string) $laravel['version'],
                'date' => $laravel['securityUntil'] !== null ? Format::day((string) $laravel['securityUntil']) : '?',
                'url' => (string) $item['guide'],
            ];
            $fixes[] = $this->make(
                'support:laravel',
                'support',
                'high',
                $this->t('support.laravel_title', $replace),
                [$this->span($this->t('support.laravel_where', $replace))],
                $this->t('support.laravel_why', $replace),
                [$this->t('support.laravel_step', $replace), $this->t('advisories.tests')],
                null,
                $this->t('support.ask'),
                ['composer audit --locked', 'php artisan wrapped --only=dependencies,support'],
            );
        }

        $php = is_array($support['php'] ?? null) ? $support['php'] : null;

        if ($php !== null && ! $php['supported']) {
            $replace = [
                'version' => (string) $php['version'],
                'source' => (string) ($php['source'] ?? ''),
                'date' => ($php['securityUntil'] ?? null) !== null ? Format::day((string) $php['securityUntil']) : '?',
            ];
            $fixes[] = $this->make(
                'support:php',
                'support',
                'high',
                $this->t('support.php_title', $replace),
                [$this->t('support.php_where', $replace)],
                $this->t('support.php_why', $replace),
                [$this->t('support.php_step')],
                $this->t('support.php_person'),
                $this->t('support.ask'),
                ['php artisan wrapped --only=support'],
            );
        }

        return $fixes;
    }

    /**
     * @param  array<string, mixed>  $crypto
     * @return list<array<string, mixed>>
     */
    private function crypto(array $crypto): array
    {
        $categories = is_array($crypto['categories'] ?? null) ? $crypto['categories'] : null;

        if ($categories === null) {
            return [];
        }

        $place = fn (array $where): string => $this->span($this->clean((string) $where['file']).(($where['line'] ?? null) !== null ? ':'.$where['line'] : '')).(isset($where['message']) ? ': '.$this->clean((string) $where['message']) : '');
        $check = [$this->t('crypto.check')];
        $fixes = [];
        $weak = array_values(array_filter((array) ($categories['legacy']['places'] ?? []), 'is_array'));

        if ($weak !== []) {
            $fixes[] = $this->make('crypto:weak', 'crypto', 'high', $this->t('crypto.weak_title'), array_map($place, $weak), $this->t('crypto.weak_why'), [$this->t('crypto.weak_step')], null, $this->t('crypto.weak_ask'), $check);
        }

        $symmetric = (array) ($categories['symmetric'] ?? []);

        if (($symmetric['status'] ?? null) === CryptoSection::READY && str_starts_with((string) ($symmetric['cipher'] ?? ''), 'AES-128')) {
            $fixes[] = $this->make(
                'crypto:aes-256',
                'crypto',
                'medium',
                $this->t('crypto.aes128_title'),
                [$this->span($this->t('crypto.aes128_where', ['cipher' => (string) $symmetric['cipher']]))],
                $this->t('crypto.aes128_why'),
                (array) $this->translator->get('wrapped::agent.crypto.aes128_steps'),
                null,
                $this->t('crypto.aes128_ask'),
                $check,
            );
        }

        $aes128 = array_values(array_filter((array) ($symmetric['places'] ?? []), 'is_array'));

        if ($aes128 !== []) {
            $fixes[] = $this->make('crypto:aes-256-code', 'crypto', 'medium', $this->t('crypto.aes128_code_title'), array_map($place, $aes128), $this->t('crypto.aes128_why'), [$this->t('crypto.aes128_code_step')], null, $this->t('crypto.weak_ask'), $check);
        }

        $signatures = (array) ($categories['signatures'] ?? []);

        if (($signatures['status'] ?? null) === CryptoSection::MIGRATE) {
            $where = array_map(fn (array $package): string => $this->span($this->clean((string) $package['package'])).': '.$this->clean((string) $package['uses']), array_values(array_filter((array) ($signatures['packages'] ?? []), 'is_array')));

            if (($signatures['jwtAlgorithm'] ?? null) !== null) {
                $where[] = 'JWT: '.$this->clean((string) $signatures['jwtAlgorithm']);
            }

            $fixes[] = $this->make(
                'crypto:signatures',
                'crypto',
                'low',
                $this->t('crypto.signatures_title'),
                [...$where, ...array_map($place, array_values(array_filter((array) ($signatures['places'] ?? []), 'is_array')))],
                $this->t('crypto.signatures_why'),
                (array) $this->translator->get('wrapped::agent.crypto.signatures_steps'),
                null,
                null,
                [],
            );
        }

        $transport = (array) ($categories['transport'] ?? []);

        if (($transport['status'] ?? null) === CryptoSection::MIGRATE) {
            $replace = ['needed' => (string) ($transport['needed'] ?? '3.5.0'), 'version' => (string) ($transport['openssl'] ?? $transport['curl'] ?? '?')];
            $fixes[] = $this->make('crypto:openssl', 'crypto', 'low', $this->t('crypto.tls_title', $replace), [$this->t('crypto.tls_where', $replace)], $this->t('crypto.tls_why', $replace), [], $this->t('crypto.tls_person'), null, ['php artisan wrapped --only=crypto']);
        }

        return $fixes;
    }

    /**
     * Sections that did not run in full, so the agent does not call them clean.
     *
     * @return list<string>
     */
    private function unchecked(Snapshot $snapshot): array
    {
        $lines = [];

        foreach ($snapshot->sections() as $id => $section) {
            if ($section->status === SectionStatus::Ok) {
                continue;
            }

            $line = $this->t('status.'.$section->status->value, ['section' => $id, 'error' => (string) $section->error]);

            foreach ($section->notes as $note) {
                $line .= ' '.$this->clean((string) $note['message']);
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  list<string>  $where
     * @param  list<string>  $steps
     * @param  list<string>  $check
     * @return array{id: string, group: string, severity: string, title: string, where: list<string>, why: string, steps: list<string>, person: string|null, ask: string|null, check: list<string>}
     */
    private function make(string $id, string $group, string $severity, string $title, array $where, string $why, array $steps, ?string $person, ?string $ask, array $check): array
    {
        return [
            'id' => $id,
            'group' => $group,
            'severity' => $severity,
            'title' => $title,
            'where' => $where,
            'why' => $why,
            'steps' => $steps,
            'person' => $person,
            'ask' => $ask,
            'check' => $check,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @param  callable(array<string, mixed>): bool  $match
     * @return array<string, mixed>|null
     */
    private function item(array $items, callable $match): ?array
    {
        foreach ($items as $item) {
            if (is_array($item) && $match($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * A Markdown code span; a backtick inside would end it early.
     */
    private function span(string $text): string
    {
        return '`'.str_replace('`', "'", $text).'`';
    }

    /**
     * Text from the repository on one line, without Markdown code marks,
     * so a file name cannot end a code span or start a new list item.
     */
    private function clean(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F`]+/u', ' ', $text));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        $line = $this->translator->get('wrapped::agent.'.$key, $replace);

        return is_string($line) ? $line : $key;
    }
}
