<?php

namespace Jtargosz\Wrapped\Support;

use DateTimeImmutable;

/**
 * Always the same moment. Used by tests and by the demo snapshot.
 */
final class FixedClock implements Clock
{
    public function __construct(private DateTimeImmutable $now) {}

    public static function at(string $moment): self
    {
        return new self(new DateTimeImmutable($moment));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
