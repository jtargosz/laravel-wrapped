<?php

namespace Jtargosz\Wrapped\Code;

/**
 * One risk a code check found. Copied from laravel-scorecard, where it is
 * Checks\Issue; a shared package will replace both after Scorecard's release.
 */
final class Issue
{
    public function __construct(
        public readonly string $message,
        public readonly ?string $file = null,
        public readonly ?int $line = null,
        public readonly ?string $snippet = null,
    ) {}

    public function location(): ?string
    {
        if ($this->file === null) {
            return null;
        }

        return $this->line !== null ? $this->file.':'.$this->line : $this->file;
    }
}
