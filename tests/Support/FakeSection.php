<?php

namespace Jtargosz\Wrapped\Tests\Support;

use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Throwable;

/**
 * A section that counts its runs and can be told to fail.
 */
final class FakeSection implements Section
{
    public int $runs = 0;

    public function __construct(private string $id, private ?Throwable $failure = null) {}

    public function id(): string
    {
        return $this->id;
    }

    public function run(SectionContext $context): SectionResult
    {
        $this->runs++;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return SectionResult::ok($this->id, ['runs' => $this->runs]);
    }
}
