<?php

namespace Jtargosz\Wrapped\Code;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * Small questions about php-parser nodes, written against the node classes
 * that php-parser 4 and 5 share.
 */
final class Ast
{
    /** Request methods that return user input. */
    private const REQUEST_GETTERS = [
        'all', 'except', 'only', 'input', 'get', 'query', 'post', 'cookie',
        'header', 'string', 'str', 'json', 'toarray', 'collect', 'keys',
    ];

    /** Request methods that return every field at once. */
    private const REQUEST_ALL = ['all', 'except', 'toarray'];

    /** Same, but only when called without a key. */
    private const REQUEST_ALL_WITHOUT_KEY = ['input', 'post', 'query'];

    private const REQUEST_FACADES = ['Request', 'Illuminate\Support\Facades\Request'];

    /** Functions that build "?, ?, ?" placeholder lists for bindings. */
    private const PLACEHOLDER_FUNCTIONS = ['implode', 'join', 'str_repeat', 'array_fill', 'trim', 'rtrim', 'ltrim'];

    /** Lowercase name of a called method, or null. */
    public static function methodName(Node $node): ?string
    {
        if (($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall)
            && $node->name instanceof Identifier) {
            return $node->name->toLowerString();
        }

        return null;
    }

    /** Lowercase name of a called global function, or null. */
    public static function functionName(Node $node): ?string
    {
        return $node instanceof FuncCall ? CodeIssue::functionName($node) : null;
    }

    /**
     * Class of a static call, fully qualified when it was imported.
     */
    public static function staticClass(StaticCall $call): ?string
    {
        return $call->class instanceof Name ? ltrim($call->class->toString(), '\\') : null;
    }

    /**
     * @param  list<string>  $classes
     */
    public static function isStaticCallOn(Node $node, array $classes): bool
    {
        return $node instanceof StaticCall && in_array(self::staticClass($node), $classes, true);
    }

    /**
     * The value of a positional argument of a call, or null.
     */
    public static function argument(Node $call, int $position): ?Expr
    {
        return self::arguments($call)[$position] ?? null;
    }

    /**
     * Values of the positional arguments of a call.
     *
     * @return list<Expr>
     */
    public static function arguments(Node $call): array
    {
        if (! $call instanceof Expr\CallLike) {
            return [];
        }

        $values = [];

        foreach ($call->getRawArgs() as $arg) {
            if ($arg instanceof Arg) {
                $values[] = $arg->value;
            }
        }

        return $values;
    }

    /**
     * A value fixed in the code: a plain string, a number or a constant.
     */
    public static function isLiteral(Expr $expr): bool
    {
        if ($expr instanceof Scalar) {
            return ! self::isInterpolated($expr);
        }

        return $expr instanceof Expr\ConstFetch || $expr instanceof Expr\ClassConstFetch;
    }

    /**
     * "id = $id" style strings: a string with variables inside.
     */
    public static function isInterpolated(Node $node): bool
    {
        if (! property_exists($node, 'parts') || ! ($node instanceof Scalar || $node instanceof Expr\ShellExec)) {
            return false;
        }

        // Literal parts are scalars that php-parser 4 also makes Expr nodes,
        // so a part is dynamic only when it is an expression and not a scalar.
        foreach ($node->parts as $part) {
            if ($part instanceof Expr && ! $part instanceof Scalar) {
                return true;
            }
        }

        return false;
    }

    /**
     * A string built from values that are not fixed in the code: interpolation,
     * concatenation or sprintf() with a variable part.
     *
     * @param  list<string>  $escapeFunctions  calls that make a part safe, such as escapeshellarg
     * @param  list<string>  $safeMethods  lowercase method names whose result is safe, such as tosql
     */
    public static function isDynamicString(Expr $expr, array $escapeFunctions = [], array $safeMethods = []): bool
    {
        if (self::isInterpolated($expr) && property_exists($expr, 'parts')) {
            foreach ($expr->parts as $part) {
                if ($part instanceof Expr && ! $part instanceof Scalar && self::isUnsafePart($part, $escapeFunctions, $safeMethods)) {
                    return true;
                }
            }

            return false;
        }

        if ($expr instanceof Concat) {
            return self::isUnsafePart($expr->left, $escapeFunctions, $safeMethods)
                || self::isUnsafePart($expr->right, $escapeFunctions, $safeMethods);
        }

        $function = self::functionName($expr);

        if (($function === 'sprintf' || $function === 'vsprintf') && $expr instanceof FuncCall) {
            foreach (array_slice(self::arguments($expr), 1) as $argument) {
                if (self::isUnsafePart($argument, $escapeFunctions, $safeMethods)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $escapeFunctions
     * @param  list<string>  $safeMethods
     */
    private static function isUnsafePart(Expr $expr, array $escapeFunctions, array $safeMethods = []): bool
    {
        if (self::isLiteral($expr) || $expr instanceof Expr\Cast\Int_ || $expr instanceof Expr\Cast\Double || $expr instanceof Expr\Cast\Bool_) {
            return false;
        }

        if ($expr instanceof Concat || self::isInterpolated($expr)) {
            return self::isDynamicString($expr, $escapeFunctions, $safeMethods);
        }

        $method = self::methodName($expr);

        if ($method !== null && in_array($method, $safeMethods, true)) {
            return false;
        }

        $function = self::functionName($expr);

        if ($function !== null && in_array($function, $escapeFunctions, true)) {
            return false;
        }

        if ($function === 'intval' || $function === 'floatval' || $function === 'count') {
            return false;
        }

        // implode(',', array_fill(0, count($ids), '?')) builds placeholders, not values.
        if ($function !== null && in_array($function, self::PLACEHOLDER_FUNCTIONS, true) && $expr instanceof FuncCall) {
            return ! self::buildsPlaceholders($expr);
        }

        return true;
    }

    private static function buildsPlaceholders(FuncCall $call): bool
    {
        $hasPlaceholder = false;

        foreach (self::arguments($call) as $argument) {
            if ($argument instanceof FuncCall && in_array(self::functionName($argument), self::PLACEHOLDER_FUNCTIONS, true)) {
                $hasPlaceholder = self::buildsPlaceholders($argument) || $hasPlaceholder;

                continue;
            }

            if ($argument instanceof Scalar\String_) {
                if (preg_match('/^[?,\s()]*$/', $argument->value) !== 1) {
                    return false;
                }

                $hasPlaceholder = $hasPlaceholder || str_contains($argument->value, '?');
            }
        }

        return $hasPlaceholder;
    }

    /**
     * $request, $req, $this->request or request().
     */
    public static function isRequestObject(Expr $expr): bool
    {
        if ($expr instanceof Variable) {
            return $expr->name === 'request' || $expr->name === 'req';
        }

        if ($expr instanceof PropertyFetch) {
            return $expr->var instanceof Variable && $expr->var->name === 'this'
                && $expr->name instanceof Identifier && $expr->name->toLowerString() === 'request';
        }

        return self::functionName($expr) === 'request' && $expr instanceof FuncCall && $expr->args === [];
    }

    /**
     * Any value taken straight from the request: $request->input('q'),
     * $request->email, request('q'), Request::get('q').
     */
    public static function isRequestData(Expr $expr): bool
    {
        if (($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) && self::isRequestObject($expr->var)) {
            return in_array(self::methodName($expr), self::REQUEST_GETTERS, true);
        }

        if ($expr instanceof PropertyFetch && self::isRequestObject($expr->var)) {
            return true;
        }

        if ($expr instanceof FuncCall && self::functionName($expr) === 'request') {
            return $expr->args !== [];
        }

        return self::isStaticCallOn($expr, self::REQUEST_FACADES) && in_array(self::methodName($expr), self::REQUEST_GETTERS, true);
    }

    /**
     * Every request field at once: $request->all(), request()->all(),
     * Request::all(), $request->except(...), $request->input().
     */
    public static function isRequestAll(Expr $expr): bool
    {
        $isCall = (($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) && self::isRequestObject($expr->var))
            || self::isStaticCallOn($expr, self::REQUEST_FACADES);

        if (! $isCall) {
            return false;
        }

        /** @var MethodCall|NullsafeMethodCall|StaticCall $expr */
        $method = self::methodName($expr);

        return in_array($method, self::REQUEST_ALL, true)
            || (in_array($method, self::REQUEST_ALL_WITHOUT_KEY, true) && $expr->args === []);
    }
}
