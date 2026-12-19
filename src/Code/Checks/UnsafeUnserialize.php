<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\String_;

/**
 * Copied from laravel-scorecard (Checks\Security\UnsafeUnserialize); the check logic is
 * unchanged, the metadata is trimmed to what Wrapped shows.
 */
final class UnsafeUnserialize implements CodeCheck
{
    use ScansPhp;

    public function id(): string
    {
        return 'unsafe-unserialize';
    }

    public function label(): string
    {
        return 'unsafe unserialize()';
    }

    public function title(): string
    {
        return 'unserialize() limits which classes it creates';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function precision(): string
    {
        return 'high';
    }

    public function why(): string
    {
        return 'unserialize() can create objects of any class. With data an attacker controls, magic methods such as __destruct() of those classes can be chained to run code on the server.';
    }

    public function needle(): string
    {
        return '/unserialize/i';
    }

    public function fixSteps(): array
    {
        return [
            'Store the data as JSON and read it with json_decode().',
            "If you need unserialize(), list the classes it may create: `unserialize(\$data, ['allowed_classes' => [Cart::class]])`, or `['allowed_classes' => false]` for plain arrays.",
        ];
    }

    public function falsePositives(): array
    {
        return [
            'Data the app wrote itself and stores where users cannot change it, such as a cache entry. Limiting allowed_classes still costs nothing.',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        $issues = $this->scanPhp($code, function (Node $node): ?string {
            if (! $node instanceof FuncCall || Ast::functionName($node) !== 'unserialize') {
                return null;
            }

            $data = Ast::argument($node, 0);

            if ($data === null || Ast::isLiteral($data) || $this->limitsClasses(Ast::argument($node, 1))) {
                return null;
            }

            return 'unserialize() may create objects of any class.';
        }, self::withoutUserInput());

        return $issues;
    }

    private function limitsClasses(?Expr $options): bool
    {
        if (! $options instanceof Array_) {
            return false;
        }

        // Null items only exist in list() destructuring, never in an argument.
        foreach ($options->items as $item) {
            if ($item->key instanceof String_ && $item->key->value === 'allowed_classes') {
                // ['allowed_classes' => true] is the unsafe default spelled out.
                return ! ($item->value instanceof ConstFetch && $item->value->name->toLowerString() === 'true');
            }
        }

        return false;
    }
}
