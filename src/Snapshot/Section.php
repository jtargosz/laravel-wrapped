<?php

namespace Jtargosz\Wrapped\Snapshot;

/**
 * One part of the snapshot, e.g. "activity". A section reads its sources
 * and returns plain data; the story decides what is shown and to whom.
 */
interface Section
{
    public function id(): string;

    /**
     * Throwing is fine: the builder records the error and runs the rest.
     */
    public function run(SectionContext $context): SectionResult;
}
