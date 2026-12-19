<?php

namespace Jtargosz\Wrapped\Secrets;

/**
 * Where SecretScanner is in a streamed `git log -p`.
 *
 * @internal
 */
final class DiffState
{
    /** @var array{sha: string, author: string, date: string}|null */
    public ?array $commit = null;

    public bool $inPeriod = false;

    /** @var array<string, true> */
    public array $commits = [];

    public ?string $file = null;

    public bool $skip = false;

    /** Whether the current file is new in this commit. */
    public bool $added = false;

    /** The added lines of a new file whose rule needs its content. */
    public string $content = '';

    public int $line = 0;

    /** @var array{0: string, 1: int}|null a private key waiting for its first line */
    public ?array $pending = null;

    /** @var list<array<string, mixed>> */
    public array $findings = [];
}
