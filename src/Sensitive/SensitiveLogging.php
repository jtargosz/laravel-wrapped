<?php

namespace Jtargosz\Wrapped\Sensitive;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\Checks\CodeCheck;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;

/**
 * Log calls that write a sensitive field or a whole model that has one:
 * Log::info('x', ['pesel' => $patient->pesel]), logger($patient),
 * Log::channel('audit')->info($request->input('diagnosis')).
 */
final class SensitiveLogging implements CodeCheck
{
    use ScansPhp;

    private const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'];

    private const LOG_FACADES = ['Log', 'Illuminate\Support\Facades\Log'];

    /** Log methods that return a logger to call a level on. */
    private const CHANNELS = ['channel', 'stack', 'build', 'withcontext', 'driver'];

    /**
     * @param  list<string>  $fields  sensitive column names, snake_case and camelCase
     * @param  array<string, string>  $models  variable name => model class of models with sensitive fields
     */
    public function __construct(
        private array $fields = [],
        private array $models = [],
    ) {}

    public function id(): string
    {
        return 'sensitive-logging';
    }

    public function label(): string
    {
        return 'sensitive data in logs';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function why(): string
    {
        return 'Log files are rarely encrypted, are copied to log services and are kept for a long time.';
    }

    public function needle(): string
    {
        // Log::..., logger(), info(), report() and Log imported under another name.
        return '/\blog\s*::|logger|\binfo\s*\(|\breport\s*\(|facades\\\\log\b/i';
    }

    public function fixSteps(): array
    {
        return ['Log the record id instead of the value or the model, or mask the value before it reaches the log.'];
    }

    public function scan(CodeIndex $code): array
    {
        if ($this->fields === [] && $this->models === []) {
            return [];
        }

        return $this->scanPhp($code, function (Node $node): ?string {
            $label = $this->logCall($node);

            if ($label === null) {
                return null;
            }

            foreach (Ast::arguments($node) as $argument) {
                $what = $this->sensitive($argument);

                if ($what !== null) {
                    return sprintf('%s() writes %s to the log.', $label, $what);
                }
            }

            return null;
        }, self::withoutUserInput());
    }

    private function logCall(Node $node): ?string
    {
        $method = Ast::methodName($node);

        if ($node instanceof StaticCall && Ast::isStaticCallOn($node, self::LOG_FACADES) && in_array($method, self::LEVELS, true)) {
            return 'Log::'.$method;
        }

        if ($node instanceof MethodCall && in_array($method, self::LEVELS, true) && $this->startsAtLogger($node->var)) {
            return 'Log::'.$method;
        }

        $function = Ast::functionName($node);

        if ($node instanceof FuncCall && in_array($function, ['logger', 'info', 'report'], true) && $node->args !== []) {
            return (string) $function;
        }

        return null;
    }

    private function startsAtLogger(Expr $expr): bool
    {
        while ($expr instanceof MethodCall && in_array(Ast::methodName($expr), self::CHANNELS, true)) {
            $expr = $expr->var;
        }

        if ($expr instanceof StaticCall) {
            return Ast::isStaticCallOn($expr, self::LOG_FACADES) && in_array(Ast::methodName($expr), self::CHANNELS, true);
        }

        return $expr instanceof FuncCall && Ast::functionName($expr) === 'logger' && $expr->args === [];
    }

    /**
     * The sensitive field or model inside a log argument, or null.
     */
    private function sensitive(Node $node, bool $whole = true): ?string
    {
        if (($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) && $node->name instanceof Node\Identifier) {
            // $patient->pesel is the field; $patient->id is not the whole model.
            return in_array($node->name->toString(), $this->fields, true) ? $node->name->toString() : $this->sensitive($node->var, false);
        }

        if (($node instanceof MethodCall || $node instanceof Expr\NullsafeMethodCall)) {
            $method = Ast::methodName($node);
            $whole = in_array($method, ['toarray', 'tojson', 'getattributes', 'attributestoarray'], true);
            $found = $this->sensitive($node->var, $whole);

            foreach ($node->args as $argument) {
                $found ??= $this->sensitive($argument);
            }

            return $found;
        }

        // ['pesel' => ...], $request->input('pesel'), $patient['pesel']
        if ($node instanceof String_) {
            return in_array($node->value, $this->fields, true) ? $node->value : null;
        }

        if ($node instanceof Expr\Variable && is_string($node->name)) {
            if (in_array($node->name, $this->fields, true)) {
                return $node->name;
            }

            return $whole && isset($this->models[$node->name]) ? 'a whole '.class_basename($this->models[$node->name]).' model' : null;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $children = $node->{$name};

            foreach (is_array($children) ? $children : [$children] as $child) {
                if ($child instanceof Node && ($found = $this->sensitive($child)) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
