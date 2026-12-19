<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * A file as it was after a main-line commit. The first version of a
 * history is the state when the period started.
 */
final class FileVersion
{
    /**
     * @param  string  $date  Y-m-d of the commit on the committer's clock, or the period start
     * @param  mixed  $state  what the parser made of the content; null when the file did not exist
     */
    public function __construct(
        public readonly ?string $sha,
        public readonly string $date,
        public readonly mixed $state,
        public readonly bool $atStart = false,
    ) {}
}
