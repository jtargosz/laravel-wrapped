<?php

namespace Jtargosz\Wrapped\Sections;

use DateInterval;
use DateTimeImmutable;
use Jtargosz\Wrapped\Code\CodeScanner;
use Jtargosz\Wrapped\Code\Issue;
use Jtargosz\Wrapped\Code\RevisionCode;
use Jtargosz\Wrapped\Git\Automation;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Period\Period;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Code risks at the start of the period and at its end, with the copied
 * Scorecard checks: which were fixed, which are new and which are still
 * open (with who added them, and whether an AI agent was involved), plus
 * the year's security work in commits and code.
 */
final class CodeSecuritySection implements Section
{
    public const ID = 'code-security';

    /** At most this many `git blame` calls for open risks. */
    public const MAX_BLAME = 50;

    /**
     * Commit messages about security, with word boundaries. "security
     * deposit" and "security question" are features, not fixes.
     */
    public const SECURITY_COMMIT = '/CVE-\d{4}-\d+|GHSA-[0-9a-z]{4}-|\bsecurity\b(?!\s+(?:deposits?|questions?|guards?|camera|cameras)\b)|\bvulnerab|\bXSS\b|\bCSRF\b|SQL ?injection|\bRCE\b|\bSSRF\b/i';

    private const ADVISORY_ID = '/CVE-\d{4}-\d+|GHSA(?:-[0-9a-z]{4}){3}/i';

    public function __construct(
        private Git $git,
        private PeriodRevisions $revisions,
        private RevisionCode $code,
        private Automation $automation,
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
        $period = $context->period;
        $config = is_array($context->config['code'] ?? null) ? $context->config['code'] : [];
        $safe = array_values(array_filter((array) ($config['blade_safe_expressions'] ?? []), 'is_string'));
        $end = $this->revisions->end($repository, $period, $context->clock->now()->format('Y-m-d')) ?? $repository->head;
        $start = $this->revisions->start($repository, $period);

        $endScan = $this->code->scan($repository, $end, $safe);
        $endFingerprints = $this->fingerprinted($endScan['issues']);
        $startScan = null;
        $startFingerprints = [];
        $earlier = [];
        $complete = true;

        // The start, then the last main-line commit of each month: a risk
        // added in February and fixed in June is in the March checkpoint.
        foreach ($this->checkpoints($repository, $period, $start, $end) as $revision) {
            if ($context->pastDeadline()) {
                $complete = false;

                break;
            }

            $scan = $this->code->scan($repository, $revision, $safe);
            $fingerprints = $this->fingerprinted($scan['issues'], $this->renames($repository, $revision, $end));

            if ($revision === $start) {
                $startScan = $scan;
                $startFingerprints = $fingerprints;
            }

            $earlier += $fingerprints;
        }

        foreach ($endScan['notes'] as $message) {
            $notes->add(Note::info('code-scan', $message));
        }

        if ($end === $repository->head && $this->uncommitted($repository)) {
            $notes->add(Note::info('code-uncommitted', 'Uncommitted changes in app/, routes/, resources/views/ and the other code folders are not part of the code risks; the last commit is.'));
        }

        if (! $complete) {
            $notes->add(Note::warning('code-partial', 'Not every month of the period was compared in time, so no risk is called fixed.', 'Run php artisan wrapped --only=code-security.'));
        }

        $fixed = $complete ? array_values(array_diff_key($earlier, $endFingerprints)) : [];
        $new = array_diff_key($endFingerprints, $startFingerprints);
        $open = [];

        foreach ($endFingerprints as $fingerprint => $issue) {
            $open[] = $issue + ['new' => $complete ? isset($new[$fingerprint]) : null];
        }

        $open = $this->withOrigins($repository, $end, $open);
        $securityCode = [];

        foreach ($endScan['code'] as $key => $count) {
            $securityCode[$key] = ['start' => $startScan['code'][$key] ?? 0, 'end' => $count];
        }

        $data = [
            'complete' => $complete,
            'start' => $start,
            'end' => $end,
            'files' => ['start' => $startScan['files'] ?? 0, 'end' => $endScan['files']],
            'fixed' => $fixed,
            'open' => $open,
            'suppressed' => $endScan['suppressed'],
            'summary' => [
                'fixed' => count($fixed),
                'new' => count($new),
                'open' => count($open),
                'fixedByCheck' => self::byCheck($fixed),
                'openByCheck' => self::byCheck($open),
                'aiOpen' => count(array_filter($open, static fn (array $issue): bool => ($issue['agents'] ?? []) !== [])),
            ],
            'commits' => $this->securityCommits($repository, $period),
            'securityCode' => $securityCode,
        ];

        return $complete ? SectionResult::ok(self::ID, $data, $notes) : SectionResult::partial(self::ID, $data, $notes);
    }

    /**
     * The start of the period and the last main-line commit before each
     * month that begins inside it, without the end itself.
     *
     * @return list<string>
     */
    private function checkpoints(RepositoryInfo $repository, Period $period, ?string $start, string $end): array
    {
        $revisions = $start !== null ? [$start] : [];
        $month = $period->from->modify('first day of next month');

        while ($month->format('Y-m-d') <= $period->toDate()) {
            $result = $this->git->run($repository->directory, ['rev-list', '-1', '--first-parent', '--before='.$month->format('Y-m-d').' 00:00:00 +0000', $end]);
            $sha = $result->successful() ? $result->trimmed() : '';

            if ($sha !== '') {
                $revisions[] = $sha;
            }

            $month = $month->modify('first day of next month');
        }

        return array_values(array_diff(array_unique($revisions), [$end]));
    }

    /**
     * check id => count, in the order of CodeScanner::checks().
     *
     * @param  list<array<string, mixed>>  $issues
     * @return array<string, int>
     */
    public static function byCheck(array $issues): array
    {
        $counts = [];

        foreach (CodeScanner::checks() as $check) {
            $count = count(array_filter($issues, static fn (array $issue): bool => $issue['check'] === $check->id()));

            if ($count > 0) {
                $counts[$check->id()] = $count;
            }
        }

        return $counts;
    }

    /**
     * Each issue keyed by check, file, the line's code without spaces and
     * its number among the same lines of that file, so moving code up or
     * down keeps the fingerprint.
     *
     * @param  list<array{check: string, issue: Issue}>  $issues
     * @param  array<string, string>  $renames  old path => new path
     * @return array<string, array<string, mixed>>
     */
    private function fingerprinted(array $issues, array $renames = []): array
    {
        $seen = [];
        $result = [];

        foreach ($issues as $found) {
            $issue = $found['issue'];
            $file = (string) $issue->file;
            $file = $renames[$file] ?? $file;
            $code = (string) preg_replace('/\s+/', '', (string) $issue->snippet);
            $key = $found['check']."\0".$file."\0".$code;
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $fingerprint = substr(hash('sha256', $key."\0".$seen[$key]), 0, 16);

            $result[$fingerprint] = [
                'check' => $found['check'],
                'file' => $file,
                'line' => $issue->line,
                'message' => $issue->message,
                'snippet' => $issue->snippet,
                'fingerprint' => $fingerprint,
            ];
        }

        return $result;
    }

    /**
     * Files renamed or moved between the two revisions.
     *
     * @return array<string, string>
     */
    private function renames(RepositoryInfo $repository, string $start, string $end): array
    {
        $arguments = ['diff', '--name-status', '-M', '-z', '--no-ext-diff', $start, $end];

        if ($repository->prefix !== '') {
            $arguments[] = '--relative';
        }

        $result = $this->git->run($repository->directory, $arguments);

        if (! $result->successful()) {
            return [];
        }

        $parts = explode("\0", rtrim($result->output, "\0"));
        $renames = [];

        for ($i = 0; $i < count($parts); $i++) {
            $status = $parts[$i];

            if (str_starts_with($status, 'R') || str_starts_with($status, 'C')) {
                if (str_starts_with($status, 'R')) {
                    $renames[$parts[$i + 1] ?? ''] = $parts[$i + 2] ?? '';
                }

                $i += 2;
            } else {
                $i++;
            }
        }

        return $renames;
    }

    /**
     * Who added each open risk, from `git blame`, at most MAX_BLAME times.
     *
     * @param  list<array<string, mixed>>  $open
     * @return list<array<string, mixed>>
     */
    private function withOrigins(RepositoryInfo $repository, string $end, array $open): array
    {
        $commits = [];

        foreach ($open as $index => $issue) {
            if ($index >= self::MAX_BLAME || $issue['line'] === null) {
                $open[$index] += ['commit' => null, 'date' => null, 'author' => null, 'agents' => []];

                continue;
            }

            $sha = $this->blame($repository, $end, (string) $issue['file'], (int) $issue['line']);
            $info = $sha === null ? null : ($commits[$sha] ??= $this->commit($repository, $sha));

            $open[$index] += [
                'commit' => $sha,
                'date' => $info['date'] ?? null,
                'author' => $info['author'] ?? null,
                'agents' => $info['agents'] ?? [],
            ];
        }

        return $open;
    }

    private function blame(RepositoryInfo $repository, string $revision, string $file, int $line): ?string
    {
        $result = $this->git->run($repository->directory, ['blame', '--porcelain', '-L', $line.','.$line, $revision, '--', $file]);

        if (! $result->successful() || preg_match('/^([0-9a-f]{40}) /', $result->output, $match) !== 1) {
            return null;
        }

        // A line the boundary commit of a shallow clone "added" is not known.
        return str_contains($result->output, "\nboundary\n") ? null : $match[1];
    }

    /**
     * @return array{date: string, author: string, agents: list<string>}|null
     */
    private function commit(RepositoryInfo $repository, string $sha): ?array
    {
        $result = $this->git->run($repository->directory, ['show', '-s', '--format=%aN%x1f%aE%x1f%aI%x1f%B', $sha]);
        $fields = explode("\x1f", $result->output, 4);

        if (! $result->successful() || count($fields) < 4) {
            return null;
        }

        preg_match_all('/^co-authored-by:\s*(.+?)\s*<([^>]*)>\s*$/mi', $fields[3], $matches, PREG_SET_ORDER);
        $coAuthors = array_map(static fn (array $match): array => ['name' => trim($match[1]), 'email' => strtolower(trim($match[2]))], $matches);

        return [
            'date' => substr($fields[2], 0, 10),
            'author' => trim($fields[0]),
            'agents' => $this->automation->agentsOf(trim($fields[0]), strtolower(trim($fields[1])), $coAuthors),
        ];
    }

    private function uncommitted(RepositoryInfo $repository): bool
    {
        $result = $this->git->run($repository->directory, ['status', '--porcelain', '--untracked-files=no', '--', ...array_map(static fn (string $folder): string => rtrim($folder, '/'), RevisionCode::FOLDERS)]);

        return $result->successful() && $result->trimmed() !== '';
    }

    /**
     * Commits of the period whose message is about security.
     *
     * @return array{count: int, advisories: int, list: list<array{sha: string, date: string, subject: string}>}
     */
    private function securityCommits(RepositoryInfo $repository, Period $period): array
    {
        $arguments = [
            'log', '--no-merges', '--format=%x1e%H%x1f%aI%x1f%B',
            '--since='.$period->from->sub(new DateInterval('P2D'))->format('Y-m-d').' 00:00:00',
            '--until='.$period->to->add(new DateInterval('P31D'))->format('Y-m-d').' 23:59:59',
            'HEAD',
        ];

        if ($repository->prefix !== '') {
            array_push($arguments, '--', '.');
        }

        $result = $this->git->run($repository->directory, $arguments);
        $list = [];
        $advisories = [];

        foreach (explode("\x1e", $result->successful() ? $result->output : '') as $record) {
            $fields = explode("\x1f", $record, 3);

            if (count($fields) < 3) {
                continue;
            }

            $date = DateTimeImmutable::createFromFormat(DATE_ATOM, trim($fields[1]));

            if ($date === false || ! $period->contains($date->format('Y-m-d')) || preg_match(self::SECURITY_COMMIT, $fields[2]) !== 1) {
                continue;
            }

            preg_match_all(self::ADVISORY_ID, $fields[2], $ids);

            foreach ($ids[0] as $id) {
                $advisories[strtoupper($id)] = true;
            }

            $list[] = ['sha' => trim($fields[0]), 'date' => $date->format('Y-m-d'), 'subject' => trim((string) strtok(trim($fields[2]), "\n"))];
        }

        usort($list, static fn (array $a, array $b): int => [$a['date'], $a['sha']] <=> [$b['date'], $b['sha']]);

        return ['count' => count($list), 'advisories' => count($advisories), 'list' => $list];
    }
}
