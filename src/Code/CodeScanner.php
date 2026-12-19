<?php

namespace Jtargosz\Wrapped\Code;

use Jtargosz\Wrapped\Code\Checks\BladeUnescapedOutput;
use Jtargosz\Wrapped\Code\Checks\CodeCheck;
use Jtargosz\Wrapped\Code\Checks\CommandInjection;
use Jtargosz\Wrapped\Code\Checks\MassAssignmentRequestAll;
use Jtargosz\Wrapped\Code\Checks\SqlInjectionRaw;
use Jtargosz\Wrapped\Code\Checks\UnguardedMassAssignment;
use Jtargosz\Wrapped\Code\Checks\UnsafeUnserialize;
use Throwable;

/**
 * Runs the copied Scorecard checks on one revision and applies the
 * wrapped-ignore and scorecard-ignore comments, as Scorecard's runner does.
 */
final class CodeScanner
{
    /**
     * @return list<CodeCheck>
     */
    public static function checks(): array
    {
        return [
            new SqlInjectionRaw,
            new MassAssignmentRequestAll,
            new UnguardedMassAssignment,
            new CommandInjection,
            new UnsafeUnserialize,
            new BladeUnescapedOutput,
        ];
    }

    /**
     * @param  list<CodeCheck>|null  $checks
     * @return array{issues: list<array{check: string, issue: Issue}>, suppressed: list<array{check: string, issue: Issue, reason: string}>, notes: list<string>, errors: list<string>}
     */
    public function scan(CodeIndex $code, ?array $checks = null): array
    {
        // A check whose needle is in no file cannot find anything there, and
        // when no check is left, the code is not even parsed. Most files of an
        // app match none, which makes a scan several times faster.
        $checks = array_values(array_filter($checks ?? self::checks(), static fn (CodeCheck $check): bool => $code->matches($check->needle())));

        if ($checks === []) {
            return ['issues' => [], 'suppressed' => [], 'notes' => [], 'errors' => []];
        }

        $notes = [];
        $note = static function (string $message) use (&$notes): void {
            $notes[] = $message;
        };
        $suppressions = Suppressions::forIndex($code, $note);
        $issues = [];
        $suppressed = [];
        $errors = [];

        foreach ($checks as $check) {
            try {
                $found = $check->scan($code);
            } catch (Throwable $e) {
                // One check that fails does not take the others with it.
                $errors[] = sprintf('%s: %s', $check->id(), get_class($e));

                continue;
            }

            foreach ($found as $issue) {
                $reason = $issue->file !== null && $issue->line !== null
                    ? $suppressions->reasonFor($check->id(), $issue->file, $issue->line)
                    : null;

                if ($reason !== null) {
                    $suppressed[] = ['check' => $check->id(), 'issue' => $issue, 'reason' => $reason];
                } else {
                    $issues[] = ['check' => $check->id(), 'issue' => $issue];
                }
            }
        }

        return ['issues' => $issues, 'suppressed' => $suppressed, 'notes' => array_values(array_unique($notes)), 'errors' => $errors];
    }
}
