<?php

namespace Jtargosz\Wrapped\Sections;

use DateTimeImmutable;
use Jtargosz\Wrapped\Git\Automation;
use Jtargosz\Wrapped\Git\CommitLogReader;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Who committed, when and how much: the numbers behind the first slides.
 */
final class ActivitySection implements Section
{
    public const ID = 'activity';

    private const TOP_FILES = 5;

    private const TOP_PEOPLE = 10;

    public function __construct(
        private Git $git,
        private CommitLogReader $reader,
        private Automation $automation,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function run(SectionContext $context): SectionResult
    {
        if (! $context->repository->hasHistory()) {
            return SectionResult::skipped(self::ID, Note::info('no-history', 'There is no Git history to read.'));
        }

        $notes = new Notes;
        $stats = new ActivityStats($context->period->fromDate(), $context->period->toDate());
        $partial = false;
        $read = 0;

        foreach ($this->reader->commits($context->repository, $context->period) as $commit) {
            $stats->add(
                $commit,
                $this->automation->classify($commit->authorName, $commit->authorEmail),
                $this->automation->agentsOf($commit->authorName, $commit->authorEmail, $commit->coAuthors),
            );

            // A page request must end in time; leaving the loop stops git.
            if (++$read % 200 === 0 && $context->pastDeadline()) {
                $partial = true;

                break;
            }
        }

        $data = $stats->toArray(self::TOP_FILES, self::TOP_PEOPLE);
        $data['birthday'] = $this->birthday($context->repository);

        if ($data['commits'] === 0) {
            $notes->add(Note::info('no-commits-in-period', 'There are no commits in this period.'));
        }

        if ($partial) {
            $notes->add(Note::warning(
                'partial',
                sprintf('Reading commits took longer than one page request may; only the newest %d were counted.', $read),
                'Run php artisan wrapped in the terminal for the full numbers.'
            ));

            return SectionResult::partial(self::ID, $data, $notes);
        }

        return SectionResult::ok(self::ID, $data, $notes);
    }

    /**
     * The day the project's first commit was written.
     *
     * @return array{date: string, sha: string, shallow: bool}|null
     */
    private function birthday(RepositoryInfo $repository): ?array
    {
        if ($repository->prefix === '') {
            $roots = $this->git->run($repository->directory, ['log', '--max-parents=0', '--format=%H%x1f%aI', 'HEAD']);
        } else {
            // The app folder's own first commit, not the monorepo's.
            $roots = $this->git->run($repository->directory, ['log', '--reverse', '--format=%H%x1f%aI', 'HEAD', '--', '.']);
        }

        if (! $roots->successful()) {
            return null;
        }

        $first = null;

        foreach (preg_split('/\R/', $roots->trimmed()) ?: [] as $line) {
            $parts = explode("\x1f", $line);
            $date = count($parts) === 2 ? DateTimeImmutable::createFromFormat(DATE_ATOM, trim($parts[1])) : false;

            if ($date === false) {
                continue;
            }

            if ($first === null || $date < $first['at']) {
                $first = ['at' => $date, 'sha' => $parts[0]];
            }

            if ($repository->prefix !== '') {
                break;
            }
        }

        if ($first === null) {
            return null;
        }

        return [
            'date' => $first['at']->format('Y-m-d'),
            'sha' => $first['sha'],
            // In a shallow clone the "first" commit is only where the clone stops.
            'shallow' => $repository->shallow,
        ];
    }
}
