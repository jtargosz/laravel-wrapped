<?php

namespace Jtargosz\Wrapped\Secrets;

use DateInterval;
use Jtargosz\Wrapped\Git\BlobReader;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Period\Period;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Looks for secrets in the lines a period's commits added and in the
 * files at HEAD. Values are matched and fingerprinted on the spot and
 * then dropped: a finding holds the rule, the place and the fingerprint.
 */
final class SecretScanner
{
    private const RECORD = "\x1e";

    private const FIELD = "\x1f";

    /** Files at HEAD larger than this are data, not configuration. */
    public const MAX_FILE = 1048576;

    public function __construct(
        private Git $git,
        private BlobReader $blobs,
        private SecretRules $rules,
    ) {}

    /**
     * The secrets added by the period's commits, oldest first.
     *
     * @param  list<string>  $exclude
     * @return array{findings: list<array<string, mixed>>, commits: int, complete: bool}
     */
    public function history(RepositoryInfo $repository, Period $period, array $exclude, float $deadline): array
    {
        $arguments = [
            'log', '-p', '-U0', '--no-merges', '--no-ext-diff', '--no-textconv', '--no-renames', '--reverse',
            '--format='.self::RECORD.'%H'.self::FIELD.'%aN'.self::FIELD.'%aI',
            '--since='.$period->from->sub(new DateInterval('P2D'))->format('Y-m-d').' 00:00:00',
            '--until='.$period->to->add(new DateInterval('P31D'))->format('Y-m-d').' 23:59:59',
            'HEAD',
        ];

        if ($repository->prefix !== '') {
            $arguments[] = '--relative';
        }

        array_push($arguments, '--', '.', ...$this->rules->excludePathspecs());

        $process = $this->git->process($repository->directory, $arguments, null);
        $process->start();

        $state = new DiffState;
        $complete = true;
        $buffer = '';

        try {
            foreach ($process->getIterator($process::ITER_SKIP_ERR) as $chunk) {
                $process->clearOutput();
                $buffer .= $chunk;
                $offset = 0;

                // Walk the lines by offset; cutting the buffer after each
                // line would copy the rest of the chunk every time.
                while (($newline = strpos($buffer, "\n", $offset)) !== false) {
                    $this->diffLine(substr($buffer, $offset, $newline - $offset), $state, $period, $exclude);
                    $offset = $newline + 1;
                }

                $buffer = substr($buffer, $offset);

                if (microtime(true) >= $deadline) {
                    $complete = false;
                    $process->stop(0);

                    break;
                }
            }
        } catch (ProcessTimedOutException) {
            $complete = false;
        }

        if ($complete) {
            $process->wait();

            if ($buffer !== '') {
                $this->diffLine($buffer, $state, $period, $exclude);
            }

            if (! $process->isSuccessful()) {
                throw new RuntimeException('git log failed: '.(strtok(trim($process->getErrorOutput()), "\n") ?: 'exit code '.$process->getExitCode()));
            }
        }

        $this->finishFile($state, $period);

        return ['findings' => $state->findings, 'commits' => count($state->commits), 'complete' => $complete];
    }

    /**
     * The secrets and sensitive files in HEAD's tree.
     *
     * @param  list<string>  $exclude
     * @return array{findings: list<array<string, mixed>>, files: int, skipped: int, complete: bool}
     */
    public function head(RepositoryInfo $repository, array $exclude, float $deadline): array
    {
        if ($repository->head === null) {
            return ['findings' => [], 'files' => 0, 'skipped' => 0, 'complete' => true];
        }

        // ls-tree gives the sizes, so large files are never read.
        $result = $this->git->run($repository->directory, ['ls-tree', '-r', '-z', '-l', 'HEAD']);

        if (! $result->successful()) {
            throw new RuntimeException('git ls-tree failed: '.$result->firstErrorLine());
        }

        $names = [];
        $paths = [];
        $findings = [];
        $skipped = 0;

        foreach (explode("\0", $result->output) as $entry) {
            if (! preg_match('/^\d+ blob [0-9a-f]+ +(\d+|-)\t(.+)$/s', $entry, $match)) {
                continue;
            }

            $path = $match[2];

            if ($this->rules->skips($path, $exclude)) {
                continue;
            }

            $file = $this->rules->needsContent($path) ? null : $this->rules->file($path, null);

            if ($file !== null) {
                $findings[] = $this->fileFinding($file, $path, null, null, null, 'head');
            }

            if ($match[1] === '-' || (int) $match[1] > self::MAX_FILE) {
                $skipped++;

                continue;
            }

            $names[] = 'HEAD:'.$repository->prefix.$path;
            $paths['HEAD:'.$repository->prefix.$path] = $path;
        }

        $complete = true;
        $files = 0;

        try {
            $this->blobs->each($repository, $names, function (string $name, ?string $content) use (&$findings, &$files, &$complete, &$skipped, $paths, $deadline): void {
                if (! $complete || $content === null) {
                    return;
                }

                if (microtime(true) >= $deadline) {
                    $complete = false;

                    return;
                }

                $path = $paths[$name];

                // Binary: a NUL byte near the start, as git decides.
                if (str_contains(substr($content, 0, 8000), "\0")) {
                    $skipped++;

                    return;
                }

                $files++;

                if ($this->rules->needsContent($path) && ($file = $this->rules->file($path, $content)) !== null) {
                    $findings[] = $this->fileFinding($file, $path, null, null, null, 'head');
                }

                $lines = preg_split('/\R/', $content) ?: [];

                foreach ($lines as $index => $line) {
                    foreach ($this->rules->line($path, $line) as [$rule, $fingerprint]) {
                        $fingerprint ??= $this->rules->multiline($rule, $lines[$index + 1] ?? '');

                        if ($fingerprint !== null) {
                            $findings[] = $this->finding($rule, $fingerprint, $path, $index + 1, null, null, null, 'head');
                        }
                    }
                }
            });
        } catch (ProcessTimedOutException) {
            $complete = false;
        }

        return ['findings' => $findings, 'files' => $files, 'skipped' => $skipped, 'complete' => $complete];
    }

    /**
     * @param  list<string>  $exclude
     */
    private function diffLine(string $line, DiffState $state, Period $period, array $exclude): void
    {
        if (str_starts_with($line, self::RECORD)) {
            $this->finishFile($state, $period);
            $fields = explode(self::FIELD, substr($line, 1));
            $date = substr((string) ($fields[2] ?? ''), 0, 10);
            $state->commit = ['sha' => $fields[0], 'author' => (string) ($fields[1] ?? ''), 'date' => $date];
            $state->inPeriod = $period->contains($date);

            if ($state->inPeriod) {
                $state->commits[$fields[0]] = true;
            }

            return;
        }

        if (! $state->inPeriod) {
            return;
        }

        if (str_starts_with($line, 'diff --git ')) {
            $this->finishFile($state, $period);
            $state->file = $this->pathFromDiff($line);
            $state->added = false;
            $state->skip = $state->file !== null && $this->rules->skips($state->file, $exclude);

            return;
        }

        if (str_starts_with($line, 'new file mode')) {
            $state->added = true;

            return;
        }

        if (str_starts_with($line, '+++ ')) {
            $path = substr($line, 4);
            $state->file = $path === '/dev/null' ? $state->file : $this->unquote(preg_replace('#^"?b/#', '', $path) ?? $path);
            $state->skip = $state->file !== null && $this->rules->skips($state->file, $exclude);

            return;
        }

        if (str_starts_with($line, '@@ ')) {
            $state->line = preg_match('/\+(\d+)/', $line, $match) === 1 ? (int) $match[1] : 0;
            $state->pending = null;

            return;
        }

        if ($state->file === null || $state->skip || ! str_starts_with($line, '+')) {
            return;
        }

        $text = substr($line, 1);
        $number = $state->line++;

        if ($state->added && $this->rules->needsContent($state->file) && strlen($state->content) < 65536) {
            $state->content .= $text."\n";
        }

        if ($state->pending !== null) {
            $fingerprint = $this->rules->multiline($state->pending[0], $text);

            if ($fingerprint !== null) {
                $state->findings[] = $this->finding($state->pending[0], $fingerprint, $state->file, $state->pending[1], ...$this->commit($state));
                $state->pending = null;
            }
        }

        foreach ($this->rules->line($state->file, $text) as [$rule, $fingerprint]) {
            if ($fingerprint === null) {
                $state->pending = [$rule, $number];

                continue;
            }

            $state->findings[] = $this->finding($rule, $fingerprint, $state->file, $number, ...$this->commit($state));
        }
    }

    /**
     * Records a sensitive file once the added file's lines are all read.
     */
    private function finishFile(DiffState $state, Period $period): void
    {
        if ($state->inPeriod && $state->added && $state->file !== null && ! $state->skip) {
            $rule = $this->rules->file($state->file, $state->content);

            if ($rule !== null) {
                $state->findings[] = $this->fileFinding($rule, $state->file, ...$this->commit($state));
            }
        }

        $state->added = false;
        $state->content = '';
        $state->pending = null;
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: string}
     */
    private function commit(DiffState $state): array
    {
        return [$state->commit['sha'] ?? null, $state->commit['date'] ?? null, $state->commit['author'] ?? null, 'history'];
    }

    /**
     * @return array<string, mixed>
     */
    private function finding(string $rule, string $fingerprint, string $path, ?int $line, ?string $sha, ?string $date, ?string $author, string $where): array
    {
        return [
            'kind' => 'secret',
            'rule' => $rule,
            'name' => $this->rules->name($rule),
            'fingerprint' => $fingerprint,
            'file' => $path,
            'line' => $line,
            'commit' => $sha,
            'date' => $date,
            'author' => $author,
            'where' => $where,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileFinding(string $rule, string $path, ?string $sha, ?string $date, ?string $author, string $where): array
    {
        return ['kind' => 'file'] + $this->finding($rule, SecretRules::fingerprint($rule, $path), $path, null, $sha, $date, $author, $where);
    }

    /**
     * "b/path" from "diff --git a/path b/path"; for a path with " b/" in it
     * the "+++" line, which follows, sets the right one.
     */
    private function pathFromDiff(string $line): ?string
    {
        $rest = substr($line, strlen('diff --git '));
        $half = intdiv(strlen($rest) - 1, 2);

        if (str_starts_with($rest, 'a/') && substr($rest, $half, 3) === ' b/') {
            return substr($rest, $half + 3);
        }

        if (preg_match('# b/(.+)$#', $rest, $match) === 1) {
            return $this->unquote($match[1]);
        }

        return null;
    }

    private function unquote(string $path): string
    {
        return str_ends_with($path, '"') ? stripcslashes(substr($path, 0, -1)) : $path;
    }
}
