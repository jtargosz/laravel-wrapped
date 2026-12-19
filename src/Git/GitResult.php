<?php

namespace Jtargosz\Wrapped\Git;

final class GitResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output,
        public readonly string $errorOutput,
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function trimmed(): string
    {
        return trim($this->output);
    }

    /**
     * The first line of stderr, for messages that must stay short.
     */
    public function firstErrorLine(): string
    {
        foreach (preg_split('/\R/', $this->errorOutput) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '') {
                return $line;
            }
        }

        return sprintf('git exited with code %d', $this->exitCode);
    }
}
