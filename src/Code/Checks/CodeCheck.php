<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\Issue;

/**
 * A code check copied from laravel-scorecard. It reports only what can be
 * seen in the code itself: a variable pasted into SQL, not a guess about
 * where that variable came from.
 */
interface CodeCheck
{
    /** The same id as in Scorecard, so scorecard-ignore comments keep working. */
    public function id(): string;

    /** What one finding is, for slides: "SQL injection risk". */
    public function label(): string;

    public function severity(): string;

    /** Why a finding matters, for the agent report. */
    public function why(): string;

    /**
     * A regex a file must match to have a finding, so other files are not
     * parsed for this check. It must match every call the check reports,
     * with any spacing and case PHP allows. Null reads every file.
     */
    public function needle(): ?string;

    /**
     * How to fix a finding, first step first.
     *
     * @return list<string>
     */
    public function fixSteps(): array;

    /**
     * @return list<Issue>
     */
    public function scan(CodeIndex $code): array;
}
