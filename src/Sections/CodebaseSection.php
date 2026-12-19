<?php

namespace Jtargosz\Wrapped\Sections;

use DateTimeImmutable;
use DateTimeZone;
use Jtargosz\Wrapped\Git\BlobReader;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Support\PathPattern;

/**
 * What the team built: new migrations, models, Livewire and Filament
 * classes, tests and TODOs, comparing the code at the start and the end
 * of the period. Moved files are neither new nor removed.
 */
final class CodebaseSection implements Section
{
    public const ID = 'codebase';

    /** At most this many files are blamed to find the oldest TODO. */
    private const BLAME_LIMIT = 50;

    /** @var array<string, mixed> */
    private array $paths;

    public function __construct(
        private Git $git,
        private PeriodRevisions $revisions,
        private BlobReader $blobs,
        ?array $paths = null,
    ) {
        $this->paths = $paths ?? require __DIR__.'/../../resources/data/laravel-paths.php';
    }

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
        $start = $this->revisions->start($repository, $context->period);
        $end = $this->revisions->end($repository, $context->period, $context->clock->now()->format('Y-m-d'));

        if ($end === null) {
            return SectionResult::skipped(self::ID, Note::info('no-code-in-period', 'The repository has no commits by the end of this period.'));
        }

        [$added, $removed] = $this->changedFiles($repository, $start ?? PeriodRevisions::EMPTY_TREE, $end);
        $startFiles = $start !== null ? $this->files($repository, $start) : [];
        $endFiles = $this->files($repository, $end);

        $tests = [
            'start' => $start !== null ? $this->countTests($repository, $start) : ['tests' => 0, 'files' => 0],
            'end' => $this->countTests($repository, $end),
        ];

        $todos = $this->todos($repository, $start, $end, $notes, $context);
        $partial = $context->pastDeadline();

        if ($partial) {
            $notes->add(Note::warning(
                'partial',
                'Searching for the oldest TODO took longer than one page request may.',
                'Run php artisan wrapped in the terminal for the full numbers.'
            ));
        }

        $data = [
            'built' => $this->byType($added),
            'removed' => $this->byType($removed),
            'files' => ['start' => count($startFiles), 'end' => count($endFiles), 'added' => count($added), 'removed' => count($removed)],
            'tests' => [
                'start' => $tests['start']['tests'],
                'end' => $tests['end']['tests'],
                'files' => ['start' => $tests['start']['files'], 'end' => $tests['end']['files']],
            ],
            'todos' => $todos,
            'skeleton' => [
                'start' => $start !== null ? $this->skeleton($repository, $start, $startFiles) : null,
                'end' => $this->skeleton($repository, $end, $endFiles),
            ],
            'startCommit' => $start,
            'endCommit' => $end,
        ];

        return $partial ? SectionResult::partial(self::ID, $data, $notes) : SectionResult::ok(self::ID, $data, $notes);
    }

    /**
     * The type of a file, e.g. "migrations", or null for other files.
     */
    public function typeOf(string $path): ?string
    {
        foreach ((array) ($this->paths['types'] ?? []) as $type => $patterns) {
            if (PathPattern::matchesAny((array) $patterns, $path)) {
                return (string) $type;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, int>
     */
    private function byType(array $paths): array
    {
        $counts = [];

        foreach ($paths as $path) {
            $type = $this->typeOf($path);

            if ($type !== null) {
                $counts[$type] = ($counts[$type] ?? 0) + 1;
            }
        }

        arsort($counts);

        return $counts;
    }

    /**
     * Files added and removed between two commits, with renames detected
     * so a moved file is neither.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function changedFiles(RepositoryInfo $repository, string $from, string $to): array
    {
        $result = $this->git->run($repository->directory, [
            'diff', '-z', '-M', '--name-status', '--diff-filter=AD', '--no-ext-diff',
            ...($repository->prefix !== '' ? ['--relative'] : []),
            $from, $to, '--', '.',
        ]);

        if (! $result->successful()) {
            return [[], []];
        }

        $parts = explode("\0", rtrim($result->output, "\0"));
        $added = [];
        $removed = [];

        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $path = $parts[$i + 1];

            if (GeneratedFiles::matches($path)) {
                continue;
            }

            if ($parts[$i] === 'A') {
                $added[] = $path;
            } elseif ($parts[$i] === 'D') {
                $removed[] = $path;
            }
        }

        return [$added, $removed];
    }

    /**
     * @return list<string> paths relative to the app folder
     */
    private function files(RepositoryInfo $repository, string $revision): array
    {
        $result = $this->git->run($repository->directory, ['ls-tree', '-r', '-z', '--name-only', $revision, '--', '.']);

        if (! $result->successful()) {
            return [];
        }

        $files = [];

        foreach (explode("\0", rtrim($result->output, "\0")) as $path) {
            if ($path !== '' && ! GeneratedFiles::matches($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * @return array{tests: int, files: int}
     */
    private function countTests(RepositoryInfo $repository, string $revision): array
    {
        $patterns = [];

        foreach ((array) ($this->paths['test_patterns'] ?? []) as $pattern) {
            $patterns[] = '-e';
            $patterns[] = (string) $pattern;
        }

        $result = $this->git->run($repository->directory, [
            'grep', '-c', '-I', '-z', '-E', ...$patterns, $revision, '--', ...array_values((array) ($this->paths['test_paths'] ?? ['tests'])),
        ]);

        // Exit code 1 means no match.
        if ($result->exitCode > 1) {
            return ['tests' => 0, 'files' => 0];
        }

        $tests = 0;
        $files = 0;

        foreach ($this->grepLines($result->output, $repository->prefix) as [$path, $value]) {
            if (str_ends_with($path, '.php')) {
                $tests += (int) $value;
                $files++;
            }
        }

        return ['tests' => $tests, 'files' => $files];
    }

    /**
     * @return array<string, mixed>
     */
    private function todos(RepositoryInfo $repository, ?string $start, string $end, Notes $notes, SectionContext $context): array
    {
        $startCount = $start !== null ? count($this->todoLines($repository, $start)) : 0;
        $lines = $this->todoLines($repository, $end);

        $byFile = [];

        foreach ($lines as [$path, $line]) {
            $byFile[$path][] = $line;
        }

        ksort($byFile);

        if (count($byFile) > self::BLAME_LIMIT) {
            $notes->add(Note::info(
                'todo-sample',
                sprintf('The oldest TODO was searched in %d of %d files that have one.', self::BLAME_LIMIT, count($byFile))
            ));
        }

        $oldest = null;

        foreach (array_slice($byFile, 0, self::BLAME_LIMIT, true) as $path => $numbers) {
            if ($context->pastDeadline()) {
                break;
            }

            foreach ($this->blame($repository, $end, (string) $path, $numbers) as $entry) {
                if ($oldest === null || $entry['time'] < $oldest['time']) {
                    $oldest = $entry;
                }
            }
        }

        return [
            'start' => $startCount,
            'end' => count($lines),
            'files' => count($byFile),
            'oldest' => $oldest === null ? null : [
                'date' => $oldest['date'],
                'file' => $oldest['file'],
                'line' => $oldest['line'],
                'text' => $oldest['text'],
                'author' => $oldest['author'],
            ],
        ];
    }

    /**
     * @return list<array{0: string, 1: int}> file and line of every TODO or FIXME
     */
    private function todoLines(RepositoryInfo $repository, string $revision): array
    {
        $exclude = array_map(
            static fn (string $folder): string => ':(exclude)'.$folder,
            array_values((array) ($this->paths['todo_exclude'] ?? []))
        );

        $result = $this->git->run($repository->directory, [
            'grep', '-n', '-I', '-z', '-w', '-E', '-e', 'TODO', '-e', 'FIXME', $revision, '--', '.', ...$exclude,
        ]);

        if ($result->exitCode > 1) {
            return [];
        }

        $lines = [];

        foreach ($this->grepLines($result->output, $repository->prefix) as [$path, $value]) {
            if (GeneratedFiles::matches($path)) {
                continue;
            }

            $number = (int) strtok($value, "\0:");

            if ($number > 0) {
                $lines[] = [$path, $number];
            }
        }

        return $lines;
    }

    /**
     * git grep -z on a revision prints "revision:path\0rest". Returns the
     * path and the rest of each line.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function grepLines(string $output, string $prefix = ''): array
    {
        $lines = [];

        foreach (preg_split('/\n/', $output) ?: [] as $line) {
            $separator = strpos($line, "\0");

            if ($separator === false) {
                continue;
            }

            $location = substr($line, 0, $separator);
            $colon = strpos($location, ':');
            $path = $colon === false ? $location : substr($location, $colon + 1);

            // Paths are relative to the app folder; older git versions print them from the top.
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                $path = substr($path, strlen($prefix));
            }

            $lines[] = [$path, substr($line, $separator + 1)];
        }

        return $lines;
    }

    /**
     * @param  list<int>  $numbers
     * @return list<array{time: int, date: string, file: string, line: int, text: string, author: string}>
     */
    private function blame(RepositoryInfo $repository, string $revision, string $path, array $numbers): array
    {
        $ranges = [];

        foreach (array_slice(array_unique($numbers), 0, 20) as $number) {
            $ranges[] = '-L';
            $ranges[] = $number.','.$number;
        }

        $result = $this->git->run($repository->directory, ['blame', '--porcelain', ...$ranges, $revision, '--', $path]);

        if (! $result->successful()) {
            return [];
        }

        $commits = [];
        $entries = [];
        $current = null;

        foreach (explode("\n", $result->output) as $line) {
            if (preg_match('/^([0-9a-f]{40}) \d+ (\d+)/', $line, $match) === 1) {
                $current = ['sha' => $match[1], 'line' => (int) $match[2]];
                $commits[$match[1]] ??= [];

                continue;
            }

            if ($current === null) {
                continue;
            }

            if (str_starts_with($line, "\t")) {
                $info = $commits[$current['sha']];

                if (isset($info['time'])) {
                    $entries[] = [
                        'time' => (int) $info['time'],
                        'date' => $this->localDate((int) $info['time'], (string) ($info['tz'] ?? '+0000')),
                        'file' => $path,
                        'line' => $current['line'],
                        'text' => mb_substr(trim(substr($line, 1)), 0, 140),
                        'author' => (string) ($info['author'] ?? ''),
                    ];
                }

                $current = null;

                continue;
            }

            [$key, $value] = array_pad(explode(' ', $line, 2), 2, '');

            if ($key === 'author-time') {
                $commits[$current['sha']]['time'] = $value;
            } elseif ($key === 'author-tz') {
                $commits[$current['sha']]['tz'] = $value;
            } elseif ($key === 'author') {
                $commits[$current['sha']]['author'] = $value;
            }
        }

        return $entries;
    }

    private function localDate(int $timestamp, string $offset): string
    {
        $zone = preg_match('/^[+-]\d{4}$/', $offset) === 1 ? new DateTimeZone($offset) : new DateTimeZone('UTC');

        return (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * "laravel-11" for the slim skeleton (bootstrap/app.php configures the
     * app), "laravel-10" for the one with HTTP and console kernels.
     *
     * @param  list<string>  $files
     */
    private function skeleton(RepositoryInfo $repository, string $revision, array $files): ?string
    {
        if (in_array('app/Http/Kernel.php', $files, true)) {
            return 'laravel-10';
        }

        if (! in_array('bootstrap/app.php', $files, true)) {
            return null;
        }

        $bootstrap = $this->blobs->read($repository, $revision.':'.$repository->prefix.'bootstrap/app.php');

        return $bootstrap !== null && str_contains($bootstrap, 'Application::configure(') ? 'laravel-11' : null;
    }
}
