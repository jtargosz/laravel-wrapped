<?php

namespace Jtargosz\Wrapped\Git;

use DateInterval;
use DateTimeImmutable;
use Generator;
use Jtargosz\Wrapped\Period\Period;
use RuntimeException;

/**
 * Streams the commits of a period from `git log`, so memory stays flat on
 * repositories with tens of thousands of commits.
 *
 * Each record is "\x1e" + fields separated by "\x1f", the raw body ends with
 * "\x1d", then -z numstat entries "added\tdeleted\tpath\0". With -z git
 * prints paths as they are, without C-style quoting.
 */
final class CommitLogReader
{
    private const RECORD = "\x1e";

    private const FIELD = "\x1f";

    private const BODY_END = "\x1d";

    /**
     * git log filters by committer date, but a commit belongs to the period
     * by its author date. Rebased or cherry-picked commits are committed
     * later than they were written, so the end gets a margin.
     */
    private const UNTIL_MARGIN_DAYS = 31;

    public function __construct(private Git $git) {}

    /**
     * The commits whose author date falls in the period, newest first.
     *
     * @return Generator<int, Commit>
     */
    public function commits(RepositoryInfo $repository, Period $period, ?float $timeout = 600.0): Generator
    {
        foreach ($this->read($repository, $this->rangeArguments($period), $timeout) as $commit) {
            if ($period->contains($commit->localDate())) {
                yield $commit;
            }
        }
    }

    /**
     * @param  list<string>  $range
     * @return Generator<int, Commit>
     */
    public function read(RepositoryInfo $repository, array $range = [], ?float $timeout = 600.0): Generator
    {
        $arguments = [
            'log',
            '-z',
            '--no-merges',
            '--no-renames',
            '--numstat',
            '--format='.self::RECORD.'%H'.self::FIELD.'%aN'.self::FIELD.'%aE'.self::FIELD.'%aI'.self::FIELD.'%cI'.self::FIELD.'%B'.self::BODY_END,
            ...$range,
            'HEAD',
        ];

        // In a monorepo, only commits that touch the app folder count, and
        // paths are relative to the app.
        if ($repository->prefix !== '') {
            $arguments[] = '--relative';
            $arguments[] = '--';
            $arguments[] = '.';
        }

        $process = $this->git->process($repository->directory, $arguments, $timeout);
        $process->start();
        $buffer = '';

        foreach ($process->getIterator($process::ITER_SKIP_ERR) as $chunk) {
            // Process keeps all output unless told otherwise.
            $process->clearOutput();
            $buffer .= $chunk;

            while (($end = strpos($buffer, self::RECORD, 1)) !== false) {
                $record = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end);
                $commit = $this->parse($record);

                if ($commit !== null) {
                    yield $commit;
                }
            }
        }

        $process->wait();

        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput());

            throw new RuntimeException('git log failed: '.($message !== '' ? strtok($message, "\n") : 'exit code '.$process->getExitCode()));
        }

        $commit = $this->parse($buffer);

        if ($commit !== null) {
            yield $commit;
        }
    }

    /**
     * @return list<string>
     */
    private function rangeArguments(Period $period): array
    {
        // A day early for authors east of the machine's timezone.
        $since = $period->from->sub(new DateInterval('P2D'));
        $until = $period->to->add(new DateInterval('P'.self::UNTIL_MARGIN_DAYS.'D'));

        return [
            '--since='.$since->format('Y-m-d').' 00:00:00',
            '--until='.$until->format('Y-m-d').' 23:59:59',
        ];
    }

    private function parse(string $record): ?Commit
    {
        if (! str_starts_with($record, self::RECORD)) {
            return null;
        }

        $bodyEnd = strrpos($record, self::BODY_END);

        if ($bodyEnd === false) {
            return null;
        }

        $fields = explode(self::FIELD, substr($record, 1, $bodyEnd - 1), 6);

        if (count($fields) < 6) {
            return null;
        }

        [$sha, $name, $email, $authored, $committed, $body] = $fields;
        $authoredAt = $this->date($authored);
        $committedAt = $this->date($committed) ?? $authoredAt;

        if ($authoredAt === null || $committedAt === null) {
            return null;
        }

        return new Commit(
            $sha,
            $this->text($name),
            strtolower(trim($email)),
            $authoredAt,
            $committedAt,
            $this->subject($body),
            $this->coAuthors($body),
            $this->files(substr($record, $bodyEnd + 1)),
        );
    }

    private function date(string $value): ?DateTimeImmutable
    {
        // %aI is strict ISO 8601 with the author's offset, e.g. 2026-03-20T22:15:00+01:00.
        $date = DateTimeImmutable::createFromFormat(DATE_ATOM, trim($value));

        return $date === false ? null : $date;
    }

    private function subject(string $body): string
    {
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '') {
                return $this->text($line);
            }
        }

        return '';
    }

    /**
     * Co-authored-by trailers anywhere in the body: squash merges keep the
     * trailers of every squashed commit in the middle of the message.
     *
     * @return list<array{name: string, email: string}>
     */
    private function coAuthors(string $body): array
    {
        if (stripos($body, 'co-authored-by') === false) {
            return [];
        }

        preg_match_all('/^[ \t]*co-authored-by:[ \t]*(.*?)[ \t]*<([^<>\s]+)>[ \t]*$/imu', $body, $matches, PREG_SET_ORDER);
        $people = [];

        foreach ($matches as $match) {
            $email = strtolower($match[2]);
            $people[$email] ??= ['name' => $this->text($match[1]), 'email' => $email];
        }

        return array_values($people);
    }

    /**
     * @return list<array{path: string, added: int|null, deleted: int|null}>
     */
    private function files(string $numstat): array
    {
        $files = [];

        foreach (explode("\0", $numstat) as $entry) {
            $entry = trim($entry, "\n");

            if ($entry === '' || preg_match('/^(\d+|-)\t(\d+|-)\t(.+)$/s', $entry, $match) !== 1) {
                continue;
            }

            $files[] = [
                'path' => $match[3],
                'added' => $match[1] === '-' ? null : (int) $match[1],
                'deleted' => $match[2] === '-' ? null : (int) $match[2],
            ];
        }

        return $files;
    }

    /**
     * Names and subjects as valid UTF-8 without control characters, because
     * they end up in JSON, HTML and SVG.
     */
    private function text(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
    }
}
