<?php

namespace Jtargosz\Wrapped\Snapshot;

use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Period\Period;
use Jtargosz\Wrapped\Support\Clock;

final class SectionContext
{
    /**
     * @param  Snapshot  $snapshot  the sections that already ran, for sections that build on others
     * @param  float|null  $deadline  microtime(true) by which a section should stop and report partial data
     */
    public function __construct(
        public readonly Period $period,
        public readonly RepositoryInfo $repository,
        public readonly Clock $clock,
        public readonly Snapshot $snapshot,
        public readonly bool $offline = false,
        public readonly bool $database = true,
        public readonly ?float $deadline = null,
        // Another folder (--path): this app's runtime and config do not describe it.
        public readonly bool $external = false,
        /** @var array<string, mixed> config('wrapped') */
        public readonly array $config = [],
        public readonly ?string $connection = null,
        public readonly ?string $probeTls = null,
    ) {}

    /**
     * Seconds left before the deadline, or null without one.
     */
    public function secondsLeft(): ?float
    {
        return $this->deadline === null ? null : max(0.0, $this->deadline - microtime(true));
    }

    public function pastDeadline(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
    }
}
