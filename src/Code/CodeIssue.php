<?php

namespace Jtargosz\Wrapped\Code;

use PhpParser\Node;
use PhpParser\Node\Name;

final class CodeIssue
{
    /**
     * An issue at a line, with the line as the snippet.
     */
    public static function at(SourceFile $file, int $line, string $message): Issue
    {
        return new Issue($message, file: $file->path, line: max(1, $line), snippet: $file->line($line));
    }

    public static function atNode(SourceFile $file, Node $node, string $message): Issue
    {
        return self::at($file, self::line($node), $message);
    }

    /**
     * A chained call starts where the chain starts, so for method calls the
     * line of the method name is used: `DB::table('x')` on one line and
     * `->whereRaw($sql)` three lines lower is reported at the second line.
     */
    public static function line(Node $node): int
    {
        if (
            ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
            && $node->name instanceof Node\Identifier
            && $node->name->getStartLine() > 0
        ) {
            return $node->name->getStartLine();
        }

        return $node->getStartLine();
    }

    /**
     * Lowercase name of a called global function, null for dynamic or
     * namespaced calls. Unqualified calls fall back to the global function,
     * so they count too.
     */
    public static function functionName(Node\Expr\FuncCall $call): ?string
    {
        $name = $call->name;

        if (! $name instanceof Name) {
            return null;
        }

        $lower = $name->toLowerString();

        return str_contains($lower, '\\') ? null : $lower;
    }
}
