<?php

namespace Jtargosz\Wrapped\Sensitive;

use Illuminate\Support\Str;
use Jtargosz\Wrapped\Code\PhpParserFactory;
use Jtargosz\Wrapped\Code\SourceFile;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use Throwable;

/**
 * Eloquent models of one revision: their table, casts, hidden and
 * mass-assignable attributes, read from the syntax tree. Values that are
 * computed at run time (a $table from config, casts merged in a trait)
 * are not seen.
 */
final class ModelReader
{
    private const BASES = [
        'Illuminate\Database\Eloquent\Model',
        'Illuminate\Foundation\Auth\User',
        'Illuminate\Database\Eloquent\Relations\Pivot',
        'Illuminate\Database\Eloquent\Relations\MorphPivot',
    ];

    /** @var array<string, list<array<string, mixed>>> blob+path => classes */
    private array $cache = [];

    /**
     * @param  array<string, string>  $files  path => contents, PHP files under app/
     * @param  array<string, string>  $blobs  path => blob id
     * @return array<string, array<string, mixed>> table => model
     */
    public function models(array $files, array $blobs = []): array
    {
        $classes = [];

        foreach ($files as $path => $contents) {
            $key = isset($blobs[$path]) ? $blobs[$path].$path : null;
            $found = $key !== null && isset($this->cache[$key]) ? $this->cache[$key] : $this->classes((string) $path, $contents);

            if ($key !== null) {
                $this->cache[$key] = $found;
            }

            foreach ($found as $class) {
                $classes[strtolower($class['class'])] = $class;
            }
        }

        // A model may extend another model of the app.
        $models = [];
        $changed = true;

        while ($changed) {
            $changed = false;

            foreach ($classes as $name => $class) {
                $parent = strtolower((string) $class['parent']);

                if (! isset($models[$name]) && (in_array($class['parent'], self::BASES, true) || isset($models[$parent]))) {
                    $models[$name] = $class;
                    $changed = true;
                }
            }
        }

        $byTable = [];

        foreach ($models as $name => $model) {
            $parent = $models[strtolower((string) $model['parent'])] ?? null;
            // Settings a model does not set itself come from its parent model.
            foreach (['casts', 'hidden', 'fillable', 'guarded'] as $key) {
                if ($parent !== null && $model[$key] === null) {
                    $model[$key] = $parent[$key];
                }
            }

            if ($model['abstract']) {
                continue;
            }

            $model['table'] ??= Str::snake(Str::pluralStudly(class_basename($model['class'])));
            $byTable[(string) $model['table']] = $model;
        }

        ksort($byTable);

        return $byTable;
    }

    /**
     * Whether mass assignment can set $attribute: listed in $fillable, or
     * $guarded is empty, or $guarded does not list it when there is no
     * $fillable. Laravel guards everything by default.
     *
     * @param  array<string, mixed>  $model
     */
    public static function assignable(array $model, string $attribute): bool
    {
        if (is_array($model['fillable'])) {
            return in_array($attribute, $model['fillable'], true);
        }

        if (is_array($model['guarded'])) {
            return ! in_array($attribute, $model['guarded'], true) && ! in_array('*', $model['guarded'], true);
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function classes(string $path, string $contents): array
    {
        try {
            $ast = PhpParserFactory::create()->parse(SourceFile::normalize($contents));
        } catch (Throwable) {
            return [];
        }

        if ($ast === null) {
            return [];
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $ast = $traverser->traverse($ast);
        $classes = [];

        /** @var list<Stmt\Class_> $found */
        $found = (new NodeFinder)->findInstanceOf($ast, Stmt\Class_::class);

        foreach ($found as $class) {
            if ($class->name === null || $class->extends === null) {
                continue;
            }

            $traits = [];

            foreach ($class->stmts as $stmt) {
                if ($stmt instanceof Stmt\TraitUse) {
                    foreach ($stmt->traits as $trait) {
                        $traits[] = $trait->toString();
                    }
                }
            }

            $classes[] = [
                'class' => $class->namespacedName !== null ? $class->namespacedName->toString() : $class->name->toString(),
                'parent' => ltrim($class->extends->toString(), '\\'),
                'abstract' => $class->isAbstract(),
                'file' => $path,
                'line' => $class->getStartLine(),
                'table' => $this->propertyString($class, 'table'),
                'casts' => $this->casts($class),
                'hidden' => $this->propertyList($class, 'hidden'),
                'fillable' => $this->propertyList($class, 'fillable'),
                'guarded' => $this->propertyList($class, 'guarded'),
                'traits' => $traits,
            ];
        }

        return $classes;
    }

    private function property(Stmt\Class_ $class, string $name): ?Expr
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\Property) {
                foreach ($stmt->props as $property) {
                    if ($property->name->toString() === $name) {
                        return $property->default;
                    }
                }
            }
        }

        return null;
    }

    private function propertyString(Stmt\Class_ $class, string $name): ?string
    {
        $value = $this->property($class, $name);

        return $value instanceof String_ ? $value->value : null;
    }

    /**
     * @return list<string>|null null when the class does not set it
     */
    private function propertyList(Stmt\Class_ $class, string $name): ?array
    {
        $value = $this->property($class, $name);

        if (! $value instanceof Expr\Array_) {
            return null;
        }

        $list = [];

        // Null items only exist in list() destructuring, never in a value.
        foreach ($value->items as $item) {
            if ($item->value instanceof String_) {
                $list[] = $item->value->value;
            }
        }

        return $list;
    }

    /**
     * $casts and casts() merged; the method wins, as in Laravel 11+.
     *
     * @return array<string, string>|null
     */
    private function casts(Stmt\Class_ $class): ?array
    {
        $arrays = [];
        $property = $this->property($class, 'casts');

        if ($property instanceof Expr\Array_) {
            $arrays[] = $property;
        }

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\ClassMethod && $stmt->name->toLowerString() === 'casts') {
                foreach ((new NodeFinder)->findInstanceOf((array) $stmt->stmts, Stmt\Return_::class) as $return) {
                    if ($return->expr instanceof Expr\Array_) {
                        $arrays[] = $return->expr;
                    }
                }
            }
        }

        if ($arrays === []) {
            return null;
        }

        $casts = [];

        foreach ($arrays as $array) {
            // Null items only exist in list() destructuring, never in a value.
            foreach ($array->items as $item) {
                if (! $item->key instanceof String_) {
                    continue;
                }

                $cast = $this->castName($item->value);

                if ($cast !== null) {
                    $casts[$item->key->value] = $cast;
                }
            }
        }

        return $casts;
    }

    /**
     * 'encrypted', AsEncryptedCollection::class, Encrypted::class.':x' or
     * AsEncryptedCollection::of(Item::class).
     */
    private function castName(Expr $value): ?string
    {
        if ($value instanceof String_) {
            return $value->value;
        }

        if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class') {
            return ltrim($value->class->toString(), '\\');
        }

        if ($value instanceof Expr\BinaryOp\Concat) {
            return $this->castName($value->left);
        }

        if ($value instanceof Expr\StaticCall && $value->class instanceof Node\Name) {
            return ltrim($value->class->toString(), '\\');
        }

        return null;
    }
}
