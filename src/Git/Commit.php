<?php

namespace Jtargosz\Wrapped\Git;

use DateTimeImmutable;

/**
 * One commit from `git log`, with the author's own clock.
 */
final class Commit
{
    /**
     * @param  list<array{name: string, email: string}>  $coAuthors  from Co-authored-by trailers
     * @param  list<array{path: string, added: int|null, deleted: int|null}>  $files  null counts for binary files
     */
    public function __construct(
        public readonly string $sha,
        public readonly string $authorName,
        public readonly string $authorEmail,
        public readonly DateTimeImmutable $authoredAt,
        public readonly DateTimeImmutable $committedAt,
        public readonly string $subject,
        public readonly array $coAuthors = [],
        public readonly array $files = [],
    ) {}

    /**
     * The day on the author's calendar, which decides the period.
     */
    public function localDate(): string
    {
        return $this->authoredAt->format('Y-m-d');
    }

    public function shortSha(): string
    {
        return substr($this->sha, 0, 7);
    }
}
