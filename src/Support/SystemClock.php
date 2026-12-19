<?php

namespace Jtargosz\Wrapped\Support;

use DateTimeImmutable;

/**
 * The real time in PHP's default timezone, which Laravel sets from app.timezone.
 */
final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }
}
