<?php

namespace Jtargosz\Wrapped\Code;

use Closure;
use PhpParser\Node;

/**
 * Copied from laravel-scorecard; takes the CodeIndex instead of the
 * Scorecard run context.
 */
trait ScansPhp
{
    /**
     * Migrations, seeders and factories run from the console with data the
     * code itself provides, never with request input. A method, because
     * traits can have constants only from PHP 8.2.
     *
     * @return list<string>
     */
    protected static function withoutUserInput(): array
    {
        return ['database/'];
    }

    /**
     * Runs $inspect on every indexed call of the scanned PHP files. A
     * returned string becomes an issue at that node.
     *
     * @param  Closure(Node, SourceFile): ?string  $inspect
     * @param  list<string>  $skip  path prefixes to leave out
     * @return list<Issue>
     */
    protected function scanPhp(CodeIndex $code, Closure $inspect, array $skip = []): array
    {
        $issues = [];

        foreach ($code->phpFiles() as $file) {
            if (! $file->parsed) {
                continue;
            }

            foreach ($skip as $prefix) {
                if (str_starts_with($file->path, $prefix)) {
                    continue 2;
                }
            }

            $found = [];

            foreach ($file->nodes(...SourceFile::INDEXED) as $node) {
                $message = $inspect($node, $file);

                if ($message !== null) {
                    $found[] = CodeIssue::atNode($file, $node, $message);
                }
            }

            // Calls of a chain are indexed outer first, which is bottom up.
            usort($found, static fn (Issue $a, Issue $b): int => $a->line <=> $b->line);
            array_push($issues, ...$found);
        }

        return $issues;
    }
}
