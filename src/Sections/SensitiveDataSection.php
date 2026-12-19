<?php

namespace Jtargosz\Wrapped\Sections;

use Illuminate\Support\Str;
use Jtargosz\Wrapped\Code\RevisionCode;
use Jtargosz\Wrapped\Code\RevisionTree;
use Jtargosz\Wrapped\Dependencies\ComposerLock;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Sensitive\ModelReader;
use Jtargosz\Wrapped\Sensitive\SchemaReader;
use Jtargosz\Wrapped\Sensitive\SensitiveFields;
use Jtargosz\Wrapped\Sensitive\SensitiveLogging;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * A map of the sensitive columns the migrations make and how the models
 * protect them (encrypted or hashed casts, $hidden, mass assignment),
 * where the code writes them to logs, and the privacy features the app
 * gained during the period. Names and code only: what the database holds
 * is Task 13's db-encryption section.
 */
final class SensitiveDataSection implements Section
{
    public const ID = 'sensitive-data';

    public const ENCRYPTED = 'encrypted';

    public const HASHED = 'hashed';

    public const PLAINTEXT = 'plaintext';

    public const NO_MODEL = 'no-model';

    private const ENCRYPTED_CLASSES = ['AsEncryptedArrayObject', 'AsEncryptedCollection'];

    public function __construct(
        private PeriodRevisions $revisions,
        private RevisionTree $tree,
        private RevisionCode $code,
        private SchemaReader $schema,
        private ModelReader $models,
        private SensitiveFields $dictionary,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function run(SectionContext $context): SectionResult
    {
        $repository = $context->repository;

        if (! $repository->hasHistory() || $repository->head === null) {
            return SectionResult::skipped(self::ID, Note::info('no-history', 'There is no Git history to read.'));
        }

        $notes = new Notes;
        $end = $this->revisions->end($repository, $context->period, $context->clock->now()->format('Y-m-d')) ?? $repository->head;
        $start = $this->revisions->start($repository, $context->period);
        $now = $this->revision($repository, $end);
        $before = $start !== null ? $this->revision($repository, $start) : null;

        if ($now['dumps'] !== []) {
            $notes->add(Note::info('schema-dump', sprintf(
                'The schema dump %s was not read; columns it makes are not on the map.',
                implode(', ', $now['dumps'])
            )));
        }

        $fields = $now['fields'];
        $logging = $this->logging($repository, $end, $fields, $now['models']);
        $massAssigned = $this->massAssignment($context, $fields, $now['models']);
        $startStatus = [];

        foreach ($before['fields'] ?? [] as $field) {
            $startStatus[$field['table'].'.'.$field['column']] = $field['status'];
        }

        foreach ($fields as $index => $field) {
            $key = $field['table'].'.'.$field['column'];
            $fields[$index]['logged'] = $logging[$field['column']] ?? [];
            $fields[$index]['massAssigned'] = $field['assignable'] ? ($massAssigned[$field['table']] ?? []) : [];
            $fields[$index]['new'] = $before === null ? null : ! isset($startStatus[$key]);
            $fields[$index]['encryptedThisPeriod'] = $before !== null && isset($startStatus[$key])
                && ! in_array($startStatus[$key], [self::ENCRYPTED, self::HASHED], true)
                && in_array($field['status'], [self::ENCRYPTED, self::HASHED], true);
        }

        $dropped = [];

        if ($before !== null) {
            $remaining = array_flip(array_map(static fn (array $field): string => $field['table'].'.'.$field['column'], $fields));

            foreach ($before['fields'] as $field) {
                if (! isset($remaining[$field['table'].'.'.$field['column']])) {
                    $dropped[] = ['table' => $field['table'], 'column' => $field['column'], 'category' => $field['category']];
                }
            }
        }

        $protected = count(array_filter($fields, static fn (array $field): bool => in_array($field['status'], [self::ENCRYPTED, self::HASHED], true)));
        $signals = ['start' => $before['signals'] ?? null, 'end' => $now['signals']];
        $config = is_array($context->config['cards'] ?? null) ? $context->config['cards'] : [];

        return SectionResult::ok(self::ID, [
            'revision' => $end,
            'start' => $start,
            'fields' => $fields,
            'dropped' => $dropped,
            'tables' => count($now['schema']),
            'models' => count($now['models']),
            // For the db-encryption section: which tables to look at and how models cast them.
            'tableNames' => array_values(array_unique([...array_map('strval', array_keys($now['schema'])), ...array_map('strval', array_keys($now['models']))])),
            'tableModels' => array_map(fn (array $model): array => [
                'model' => $model['class'],
                'casts' => array_map(fn (string $cast): string => $this->status($cast), (array) $model['casts']),
            ], $now['models']),
            'migrationColumns' => array_map(static fn (array $columns): array => array_keys($columns), $now['schema']),
            'signals' => $signals,
            'shipped' => $before === null ? [] : array_values(array_diff(array_keys($now['signals']), array_keys($before['signals']), ['health-standards', 'backup-tool'])),
            'summary' => [
                'fields' => count($fields),
                'protected' => $protected,
                'encrypted' => count(array_filter($fields, static fn (array $field): bool => $field['status'] === self::ENCRYPTED)),
                'hashed' => count(array_filter($fields, static fn (array $field): bool => $field['status'] === self::HASHED)),
                'plaintext' => count(array_filter($fields, static fn (array $field): bool => $field['status'] === self::PLAINTEXT)),
                'noModel' => count(array_filter($fields, static fn (array $field): bool => $field['status'] === self::NO_MODEL)),
                'logged' => count(array_filter($fields, static fn (array $field): bool => $field['logged'] !== [])),
                'encryptedThisPeriod' => count(array_filter($fields, static fn (array $field): bool => $field['encryptedThisPeriod'])),
                'dropped' => count($dropped),
                'categories' => array_values(array_unique(array_column($fields, 'category'))),
            ],
            'categoryNames' => array_combine(
                array_values(array_unique(array_column($fields, 'category'))),
                array_map(fn (string $category): string => $this->dictionary->categoryName($category), array_values(array_unique(array_column($fields, 'category'))))
            ),
            'showCategories' => (bool) ($config['show_sensitive_categories'] ?? false),
            'verifiedAt' => (string) ($this->dictionary->data()['verified_at'] ?? ''),
        ], $notes);
    }

    /**
     * Schema, models, sensitive fields and privacy signals of a revision.
     *
     * @return array{schema: array<string, array<string, array{type: string, file: string, line: int}>>, models: array<string, array<string, mixed>>, fields: list<array<string, mixed>>, signals: array<string, string>, dumps: list<string>}
     */
    private function revision(RepositoryInfo $repository, string $revision): array
    {
        $files = $this->tree->files($repository, $revision);
        $migrations = array_filter($files, static fn (string $blob, string $path): bool => str_starts_with($path, 'database/migrations/') && str_ends_with($path, '.php'), ARRAY_FILTER_USE_BOTH);
        $code = array_filter($files, static fn (string $blob, string $path): bool => str_ends_with($path, '.php') && RevisionCode::scanned($path), ARRAY_FILTER_USE_BOTH);
        $app = array_filter($code, static fn (string $blob, string $path): bool => str_starts_with($path, 'app/') && ! str_ends_with($path, '.blade.php'), ARRAY_FILTER_USE_BOTH);
        $dumps = array_values(array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, 'database/schema/') && str_ends_with($path, '.sql')));
        $contents = $this->tree->read($repository, $code + (isset($files['composer.lock']) ? ['composer.lock' => $files['composer.lock']] : []));

        $schema = $this->schema->schema(array_intersect_key($contents, $migrations), $migrations);
        $models = $this->models->models(array_intersect_key($contents, $app), $app);
        $fields = [];

        foreach ($schema as $table => $columns) {
            foreach ($columns as $column => $where) {
                $category = $this->dictionary->category((string) $column, (string) $table);

                if ($category === null) {
                    continue;
                }

                $model = $models[$table] ?? null;

                $fields[] = [
                    'table' => (string) $table,
                    'column' => (string) $column,
                    'category' => $category,
                    'type' => $where['type'],
                    'migration' => $where['file'],
                    'line' => $where['line'],
                    'model' => $model['class'] ?? null,
                    'modelFile' => $model['file'] ?? null,
                    'cast' => $model['casts'][$column] ?? null,
                    'status' => $model === null ? self::NO_MODEL : $this->status($model['casts'][$column] ?? null),
                    'hidden' => $model === null ? null : in_array($column, (array) $model['hidden'], true),
                    'assignable' => $model !== null && ModelReader::assignable($model, (string) $column),
                ];
            }
        }

        $packages = array_keys(ComposerLock::parse($contents['composer.lock'] ?? '') ?? []);
        unset($contents['composer.lock']);

        return [
            'schema' => $schema,
            'models' => $models,
            'fields' => $fields,
            'signals' => $this->signals($contents, $packages),
            'dumps' => $dumps,
        ];
    }

    private function status(?string $cast): string
    {
        if ($cast === null) {
            return self::PLAINTEXT;
        }

        $lower = strtolower($cast);

        if ($lower === 'encrypted' || str_starts_with($lower, 'encrypted:') || in_array(class_basename($cast), self::ENCRYPTED_CLASSES, true) || str_contains(class_basename($cast), 'Encrypt')) {
            return self::ENCRYPTED;
        }

        return $lower === 'hashed' ? self::HASHED : self::PLAINTEXT;
    }

    /**
     * Log calls with a sensitive field or model, by column.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, array<string, mixed>>  $models
     * @return array<string, list<array{file: string|null, line: int|null}>>
     */
    private function logging(RepositoryInfo $repository, string $revision, array $fields, array $models): array
    {
        if ($fields === []) {
            return [];
        }

        $names = [];
        $variables = [];
        $byModel = [];

        foreach ($fields as $field) {
            $names[$field['column']] = $field['column'];
            $names[Str::camel($field['column'])] = $field['column'];

            if ($field['model'] !== null && $field['status'] !== self::HASHED) {
                $base = class_basename((string) $field['model']);
                $variables[lcfirst($base)] = (string) $field['model'];
                $variables[Str::camel(Str::plural($base))] = (string) $field['model'];
                $byModel[(string) $field['model']][] = $field['column'];
            }
        }

        $check = new SensitiveLogging(array_keys($names), $variables);
        $found = [];

        foreach ($this->code->scan($repository, $revision, [], [$check])['issues'] as $item) {
            $issue = $item['issue'];
            $place = ['file' => $issue->file, 'line' => $issue->line];

            if (preg_match('/writes a whole (\w+) model/', $issue->message, $match) === 1) {
                foreach ($byModel as $class => $columns) {
                    if (class_basename($class) === $match[1]) {
                        foreach ($columns as $column) {
                            $found[$column][] = $place;
                        }
                    }
                }

                continue;
            }

            if (preg_match('/writes (\w+) to the log/', $issue->message, $match) === 1) {
                $found[$names[$match[1]] ?? $match[1]][] = $place;
            }
        }

        return $found;
    }

    /**
     * Mass-assignment risks from the code-security section on models that
     * have sensitive fields: Patient::create($request->all()).
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, array<string, mixed>>  $models
     * @return array<string, list<array{file: string, line: int|null}>> table => places
     */
    private function massAssignment(SectionContext $context, array $fields, array $models): array
    {
        $open = (array) ($context->snapshot->data(CodeSecuritySection::ID)['open'] ?? []);
        $places = [];

        foreach (array_unique(array_column($fields, 'table')) as $table) {
            $model = $models[$table] ?? null;

            if ($model === null) {
                continue;
            }

            $base = class_basename((string) $model['class']);
            $variable = '$'.lcfirst($base).'->';

            foreach ($open as $issue) {
                $snippet = (string) ($issue['snippet'] ?? '');

                if (($issue['check'] ?? null) === 'mass-assignment-request-all' && (str_contains($snippet, $base.'::') || str_contains($snippet, $variable))) {
                    $places[$table][] = ['file' => (string) $issue['file'], 'line' => $issue['line'] ?? null];
                }
            }
        }

        return $places;
    }

    /**
     * Privacy signals: signal id => where it was found.
     *
     * @param  array<string, string>  $contents
     * @param  list<string>  $packages
     * @return array<string, string>
     */
    private function signals(array $contents, array $packages): array
    {
        $found = [];

        foreach ((array) ($this->dictionary->data()['signals'] ?? []) as $id => $signal) {
            foreach ((array) ($signal['packages'] ?? []) as $package) {
                if (in_array($package, $packages, true)) {
                    $found[(string) $id] = 'composer.lock: '.$package;

                    continue 2;
                }
            }

            foreach ((array) ($signal['code'] ?? []) as $pattern) {
                foreach ($contents as $path => $content) {
                    if (preg_match((string) $pattern, $content) === 1) {
                        $found[(string) $id] = (string) $path;

                        continue 3;
                    }
                }
            }
        }

        ksort($found);

        return $found;
    }
}
