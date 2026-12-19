<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;

/**
 * Copied from laravel-scorecard (Checks\Security\SqlInjectionRaw); the check logic is
 * unchanged, the metadata is trimmed to what Wrapped shows.
 */
final class SqlInjectionRaw implements CodeCheck
{
    use ScansPhp;

    /** Builder methods that put their first argument into the SQL as is. */
    private const RAW_METHODS = [
        'whereraw' => 'whereRaw', 'orwhereraw' => 'orWhereRaw', 'havingraw' => 'havingRaw',
        'orhavingraw' => 'orHavingRaw', 'orderbyraw' => 'orderByRaw', 'groupbyraw' => 'groupByRaw',
        'selectraw' => 'selectRaw', 'fromraw' => 'fromRaw',
    ];

    /** DB facade methods that take a full SQL statement. */
    private const DB_METHODS = [
        'raw' => 'raw', 'select' => 'select', 'selectone' => 'selectOne', 'scalar' => 'scalar',
        'cursor' => 'cursor', 'statement' => 'statement', 'unprepared' => 'unprepared',
        'affectingstatement' => 'affectingStatement', 'insert' => 'insert', 'update' => 'update', 'delete' => 'delete',
    ];

    private const DB_FACADES = ['DB', 'Illuminate\Support\Facades\DB'];

    /**
     * Methods that return SQL with placeholders (toSql) or identifiers that
     * come from the code, such as the table name of a model.
     */
    private const SAFE_SQL_METHODS = [
        'tosql', 'gettable', 'gettableprefix', 'getkeyname', 'getqualifiedkeyname',
        'qualifycolumn', 'getforeignkey', 'getqualifiedforeignkeyname', 'wrap', 'wraptable',
    ];

    public function id(): string
    {
        return 'sql-injection-raw';
    }

    public function label(): string
    {
        return 'SQL injection risk';
    }

    public function title(): string
    {
        return 'Raw SQL takes values as bindings';
    }

    public function severity(): string
    {
        return 'high';
    }

    public function precision(): string
    {
        return 'medium';
    }

    public function why(): string
    {
        return 'Raw SQL methods send their first argument to the database unchanged. A value pasted into that string can change the query, letting an attacker read or delete any data.';
    }

    public function needle(): string
    {
        // whereRaw( and the other *Raw( methods, DB:: and DB imported under another name.
        return '/raw\s*\(|\bdb\s*::|facades\\\\db\b/i';
    }

    public function fixSteps(): array
    {
        return [
            "Replace each value in the SQL with ? and pass the values as bindings: `whereRaw('price > ?', [\$price])`, `DB::select('select * from users where email = ?', [\$email])`.",
            'Column names and sort directions cannot be bindings. Check them against a fixed list first, for example with in_array($column, [...], true). The check cannot see that list, so the issue stays until someone on the team silences it with a wrapped-ignore comment.',
        ];
    }

    public function falsePositives(): array
    {
        return [
            'A column name or sort direction that the code checks against a fixed list before it goes into the SQL. The check does not follow that list.',
            'A value built from constants or config only, if it reaches the SQL through concatenation with a variable.',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        $issues = $this->scanPhp($code, function (Node $node): ?string {
            $name = $this->methodLabel($node);

            if ($name === null) {
                return null;
            }

            /** @var MethodCall|NullsafeMethodCall|StaticCall $node */
            $sql = Ast::argument($node, 0);

            if ($sql === null) {
                return null;
            }

            if (Ast::isRequestData($sql)) {
                return sprintf('%s() runs SQL taken straight from the request.', $name);
            }

            if (Ast::isDynamicString($sql, [], self::SAFE_SQL_METHODS)) {
                return sprintf('%s() builds SQL from a variable instead of using bindings.', $name);
            }

            return null;
        }, self::withoutUserInput());

        return $issues;
    }

    private function methodLabel(Node $node): ?string
    {
        $method = Ast::methodName($node);

        if ($method === null) {
            return null;
        }

        if (isset(self::RAW_METHODS[$method])) {
            return self::RAW_METHODS[$method];
        }

        if (! isset(self::DB_METHODS[$method])) {
            return null;
        }

        if (Ast::isStaticCallOn($node, self::DB_FACADES)) {
            return 'DB::'.self::DB_METHODS[$method];
        }

        // DB::connection('reports')->select('...'). Only a call made right on
        // the connection: DB::connection()->table('x')->select() is the builder.
        if ($node instanceof MethodCall
            && $node->var instanceof StaticCall
            && Ast::isStaticCallOn($node->var, self::DB_FACADES)
            && Ast::methodName($node->var) === 'connection') {
            return 'DB::connection()->'.self::DB_METHODS[$method];
        }

        return null;
    }
}
