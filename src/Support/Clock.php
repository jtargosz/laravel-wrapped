<?php

namespace Jtargosz\Wrapped\Support;

use DateTimeImmutable;

/**
 * The source of "now", so periods and countdowns can be tested with a fixed date.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
