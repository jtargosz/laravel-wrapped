<?php

namespace Jtargosz\Wrapped\Sensitive;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\PhpParserFactory;
use Jtargosz\Wrapped\Code\SourceFile;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use Throwable;

/**
 * The tables and columns that the migrations of one revision build, read
 * from their syntax trees in file name order, the order Laravel runs them.
 * Only up() counts. Columns made by raw SQL or a schema dump are not seen.
 */
final class SchemaReader
{
    private const FACADES = ['Schema', 'Illuminate\Support\Facades\Schema'];

    /** Blueprint methods whose first argument is a column name. */
    private const COLUMN_TYPES = [
        'string', 'char', 'text', 'tinytext', 'mediumtext', 'longtext', 'integer', 'tinyinteger', 'smallinteger', 'mediuminteger',
        'biginteger', 'unsignedinteger', 'unsignedtinyinteger', 'unsignedsmallinteger', 'unsignedmediuminteger', 'unsignedbiginteger',
        'decimal', 'unsigneddecimal', 'float', 'double', 'boolean', 'date', 'datetime', 'datetimetz', 'time', 'timetz', 'timestamp',
        'timestamptz', 'year', 'json', 'jsonb', 'binary', 'uuid', 'ulid', 'enum', 'set', 'ipaddress', 'macaddress', 'foreignid',
        'foreignuuid', 'foreignulid', 'geometry', 'geography', 'point', 'vector',
    ];

    /** @var array<string, list<array<string, mixed>>> blob => operations */
    private array $cache = [];

    /**
     * @param  array<string, string>  $migrations  path => contents
     * @param  array<string, string>  $blobs  path => blob id, to reuse parsed files
     * @return array<string, array<string, array{type: string, file: string, line: int}>> table => column => where it was made
     */
    public function schema(array $migrations, array $blobs = []): array
    {
        uksort($migrations, static fn (string $a, string $b): int => strcmp(basename($a), basename($b)) ?: strcmp($a, $b));
        $tables = [];

        foreach ($migrations as $path => $contents) {
            $key = $blobs[$path] ?? null;
            $operations = $key !== null && isset($this->cache[$key.$path]) ? $this->cache[$key.$path] : $this->operations((string) $path, $contents);

            if ($key !== null) {
                $this->cache[$key.$path] = $operations;
            }

            foreach ($operations as $operation) {
                $table = $operation['table'];

                switch ($operation['op']) {
                    case 'create':
                        $tables[$table] = [];
                        break;
                    case 'drop':
                        unset($tables[$table]);
                        break;
                    case 'rename':
                        if (isset($tables[$table])) {
                            $tables[$operation['to']] = $tables[$table];
                            unset($tables[$table]);
                        }
                        break;
                    case 'column':
                        $tables[$table][$operation['column']] = ['type' => $operation['type'], 'file' => $operation['file'], 'line' => $operation['line']];
                        break;
                    case 'rename-column':
                        if (isset($tables[$table][$operation['column']])) {
                            $tables[$table][$operation['to']] = $tables[$table][$operation['column']];
                            unset($tables[$table][$operation['column']]);
                        }
                        break;
                    case 'drop-column':
                        unset($tables[$table][$operation['column']]);
                        break;
                }
            }
        }

        ksort($tables);

        return $tables;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function operations(string $path, string $contents): array
    {
        try {
            $ast = PhpParserFactory::create(true)->parse(SourceFile::normalize($contents));
        } catch (Throwable) {
            return [];
        }

        if ($ast === null) {
            return [];
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $ast = $traverser->traverse($ast);
        $finder = new NodeFinder;
        $up = $finder->findFirst($ast, static fn (Node $node): bool => $node instanceof ClassMethod && $node->name->toLowerString() === 'up');
        $scope = $up instanceof ClassMethod ? (array) $up->stmts : $ast;
        $operations = [];

        /** @var list<StaticCall|MethodCall> $calls */
        $calls = $finder->find($scope, static fn (Node $node): bool => $node instanceof StaticCall || $node instanceof MethodCall);

        foreach ($calls as $call) {
            if (! $this->onSchema($call)) {
                continue;
            }

            $method = Ast::methodName($call);
            $table = $this->string(Ast::argument($call, 0));

            if ($table === null) {
                continue;
            }

            if ($method === 'create' || $method === 'table') {
                if ($method === 'create') {
                    $operations[] = ['op' => 'create', 'table' => $table];
                }

                array_push($operations, ...$this->blueprint($table, Ast::argument($call, 1), $path));
            } elseif ($method === 'rename') {
                $to = $this->string(Ast::argument($call, 1));

                if ($to !== null) {
                    $operations[] = ['op' => 'rename', 'table' => $table, 'to' => $to];
                }
            } elseif ($method === 'drop' || $method === 'dropifexists') {
                $operations[] = ['op' => 'drop', 'table' => $table];
            }
        }

        return $operations;
    }

    /**
     * Schema::create() and Schema::connection('x')->create().
     */
    private function onSchema(StaticCall|MethodCall $call): bool
    {
        if ($call instanceof StaticCall) {
            return Ast::isStaticCallOn($call, self::FACADES);
        }

        return $call->var instanceof StaticCall && Ast::isStaticCallOn($call->var, self::FACADES) && Ast::methodName($call->var) === 'connection';
    }

    /**
     * The column calls of a Schema::create() or Schema::table() callback.
     *
     * @return list<array<string, mixed>>
     */
    private function blueprint(string $table, ?Expr $callback, string $path): array
    {
        if (! $callback instanceof Expr\Closure && ! $callback instanceof Expr\ArrowFunction) {
            return [];
        }

        $parameter = $callback->params[0]->var ?? null;

        if (! $parameter instanceof Expr\Variable || ! is_string($parameter->name)) {
            return [];
        }

        $name = $parameter->name;
        $body = $callback instanceof Expr\Closure ? $callback->stmts : [$callback->expr];
        $operations = [];

        /** @var list<MethodCall> $calls */
        $calls = (new NodeFinder)->find($body, static fn (Node $node): bool => $node instanceof MethodCall
            && $node->var instanceof Expr\Variable && $node->var->name === $name);

        // NodeFinder visits outer calls first; ->nullable() wraps ->string().
        usort($calls, static fn (MethodCall $a, MethodCall $b): int => $a->getStartFilePos() <=> $b->getStartFilePos() ?: $a->getStartLine() <=> $b->getStartLine());

        foreach ($calls as $call) {
            $method = (string) Ast::methodName($call);
            $first = Ast::argument($call, 0);

            if (in_array($method, self::COLUMN_TYPES, true) && ($column = $this->string($first)) !== null) {
                $operations[] = ['op' => 'column', 'table' => $table, 'column' => $column, 'type' => $method, 'file' => $path, 'line' => $call->getStartLine()];
            } elseif ($method === 'renamecolumn' && ($from = $this->string($first)) !== null && ($to = $this->string(Ast::argument($call, 1))) !== null) {
                $operations[] = ['op' => 'rename-column', 'table' => $table, 'column' => $from, 'to' => $to];
            } elseif ($method === 'dropcolumn' || $method === 'dropcolumns') {
                foreach ($this->strings($call) as $column) {
                    $operations[] = ['op' => 'drop-column', 'table' => $table, 'column' => $column];
                }
            }
        }

        return $operations;
    }

    /**
     * dropColumn('a'), dropColumn('a', 'b') and dropColumn(['a', 'b']).
     *
     * @return list<string>
     */
    private function strings(MethodCall $call): array
    {
        $values = [];

        foreach (Ast::arguments($call) as $argument) {
            if ($argument instanceof Expr\Array_) {
                // Null items only exist in list() destructuring, never in a value.
                foreach ($argument->items as $item) {
                    $value = $this->string($item->value);

                    if ($value !== null) {
                        $values[] = $value;
                    }
                }
            } elseif (($value = $this->string($argument)) !== null) {
                $values[] = $value;
            }
        }

        return $values;
    }

    private function string(?Expr $expr): ?string
    {
        return $expr instanceof String_ ? $expr->value : null;
    }
}
