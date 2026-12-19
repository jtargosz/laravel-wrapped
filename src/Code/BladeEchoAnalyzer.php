<?php

namespace Jtargosz\Wrapped\Code;

use Closure;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Parser;

/**
 * Decides from the syntax tree of a {!! !!} expression whether what it
 * prints can hold unescaped user input. Every printed part must be safe:
 * a concatenation, ?? or ?: is as safe as its weakest part.
 *
 * Patterns from blade_safe_expressions cover one variable, property, array
 * value, call or constant, never an operator, so `$page->html` does not
 * make `$page->html.$name` safe.
 */
final class BladeEchoAnalyzer
{
    /** Nodes a pattern can cover. */
    private const ATOMS = [
        Variable::class,
        Expr\PropertyFetch::class,
        Expr\NullsafePropertyFetch::class,
        Expr\StaticPropertyFetch::class,
        Expr\ArrayDimFetch::class,
        FuncCall::class,
        MethodCall::class,
        NullsafeMethodCall::class,
        StaticCall::class,
        Expr\ConstFetch::class,
        Expr\ClassConstFetch::class,
        Expr\New_::class,
    ];

    /** Functions that escape their argument or return fixed markup. */
    private const ESCAPING_FUNCTIONS = ['e', 'htmlspecialchars', 'htmlentities', 'csrf_field'];

    /** Functions that add fixed markup around an argument that must be safe itself. */
    private const WRAPPING_FUNCTIONS = ['nl2br', 'method_field'];

    /**
     * Methods of Laravel objects that return HTML Laravel built: pagination
     * links, views, Htmlable, Fortify's QR code. Only with fixed arguments:
     * a Markdown renderer's toHtml($comment->body) or a parser's render($text)
     * returns whatever HTML the user typed.
     */
    private const HTML_METHODS = ['links', 'render', 'tohtml', 'twofactorqrcodesvg'];

    /**
     * ComponentAttributeBag methods that return the bag. Blade escapes the
     * attributes of a component tag when it compiles them, and merge()
     * escapes the defaults it adds unless its escape argument is false.
     * get() and first() return raw values, so they end the chain as unsafe.
     */
    private const BAG_METHODS = [
        'only', 'except', 'filter', 'wherestartswith', 'wheredoesntstartwith', 'thatstartwith',
        'onlyprops', 'exceptprops', 'class', 'style', 'merge',
    ];

    /** Variables that hold HTML Blade or Laravel built: the slot of a component, the attribute bag, Fortify's QR code. */
    private const HTML_VARIABLES = ['slot', 'attributes', 'qrCodeSvg'];

    /**
     * Static calls that return escaped or cleaned HTML, lowercase, with the
     * Composer package that must be installed, or null.
     */
    private const SAFE_STATIC_CALLS = [
        'js::from' => null,
        'illuminate\support\js::from' => null,
        'purifier::clean' => self::PURIFIER,
        'mews\purifier\facades\purifier::clean' => self::PURIFIER,
        'purify::clean' => self::PURIFY,
        'stevebauman\purify\facades\purify::clean' => self::PURIFY,
    ];

    /** Its clean() helper and Purifier facade sanitize HTML with HTMLPurifier. */
    private const PURIFIER = 'mews/purifier';

    private const PURIFY = 'stevebauman/purify';

    /**
     * URL helpers that print the app's root plus the path they get as is,
     * so they are safe only with fixed arguments. route() is safe with any:
     * Laravel runs rawurlencode() over the whole URL and restores only
     * characters that cannot end an attribute or open a tag.
     */
    private const URL_FUNCTIONS = ['url', 'asset', 'secure_url', 'secure_asset'];

    /**
     * Functions that return a string, so merge() escapes their result.
     * Other calls may return an object such as str() or an HtmlString,
     * which merge() prints as is.
     */
    private const STRING_FUNCTIONS = ['e', '__', 'trans', 'route', 'url', 'asset', 'secure_url', 'secure_asset', 'implode', 'sprintf'];

    private Parser $parser;

    /** @var Closure(string): bool */
    private Closure $installed;

    /**
     * @param  list<string>  $patterns  regexes built from blade_safe_expressions
     * @param  (Closure(string): bool)|null  $installed  whether a Composer package is installed; none is without it
     */
    public function __construct(private array $patterns = [], ?Closure $installed = null)
    {
        $this->parser = PhpParserFactory::create(true);
        $this->installed = $installed ?? static fn (string $package): bool => false;
    }

    public function isSafe(string $expression): bool
    {
        $expression = trim($expression);
        $code = '<?php '.$expression.';';

        try {
            $statements = $this->parser->parse($code);
        } catch (Error) {
            $statements = null;
        }

        // Not one PHP expression: only a pattern for all of it can vouch for it.
        if ($statements === null || count($statements) !== 1 || ! $statements[0] instanceof Stmt\Expression) {
            return $this->matches(self::normalize($expression));
        }

        return $this->safe($statements[0]->expr, $code);
    }

    private function safe(Expr $expr, string $code): bool
    {
        if ($this->isAtom($expr) && $this->matches($this->text($expr, $code))) {
            return true;
        }

        if ($expr instanceof Scalar) {
            return $this->interpolationIsSafe($expr, $code);
        }

        if ($expr instanceof Expr\ConstFetch || $expr instanceof Expr\ClassConstFetch
            || $expr instanceof Expr\Cast\Int_ || $expr instanceof Expr\Cast\Double || $expr instanceof Expr\Cast\Bool_) {
            return true;
        }

        if ($expr instanceof BinaryOp\Concat || $expr instanceof BinaryOp\Coalesce) {
            return $this->safe($expr->left, $code) && $this->safe($expr->right, $code);
        }

        // $a ? $b : $c prints $b or $c, $a ?: $c prints $a or $c.
        if ($expr instanceof Expr\Ternary) {
            return $this->safe($expr->if ?? $expr->cond, $code) && $this->safe($expr->else, $code);
        }

        if ($expr instanceof FuncCall) {
            return $this->safeFunction($expr, $code);
        }

        if ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
            return ($this->returnsHtml($expr) && $this->hasFixedArguments($expr)) || $this->isAttributeBag($expr);
        }

        if ($expr instanceof StaticCall) {
            return $this->safeStaticCall($expr);
        }

        return $expr instanceof Variable && is_string($expr->name) && in_array($expr->name, self::HTML_VARIABLES, true);
    }

    /**
     * A plain literal, or a string whose interpolated parts are all safe.
     */
    private function interpolationIsSafe(Scalar $string, string $code): bool
    {
        if (! Ast::isInterpolated($string) || ! property_exists($string, 'parts')) {
            return true;
        }

        // Literal parts are scalars, which php-parser 4 also makes Expr nodes.
        foreach ($string->parts as $part) {
            if ($part instanceof Expr && ! $part instanceof Scalar && ! $this->safe($part, $code)) {
                return false;
            }
        }

        return true;
    }

    private function safeFunction(FuncCall $call, string $code): bool
    {
        $name = CodeIssue::functionName($call);
        $arguments = Ast::arguments($call);

        if ($name === null) {
            return false;
        }

        if (in_array($name, self::ESCAPING_FUNCTIONS, true)) {
            return true;
        }

        if (in_array($name, self::WRAPPING_FUNCTIONS, true)) {
            return isset($arguments[0]) && $this->safe($arguments[0], $code);
        }

        if ($name === '__' || $name === 'trans') {
            return $this->safeTranslation($arguments, $code);
        }

        if ($name === 'route') {
            return true;
        }

        if (in_array($name, self::URL_FUNCTIONS, true)) {
            return $arguments !== [] && array_filter($arguments, static fn (Expr $argument): bool => ! Ast::isLiteral($argument)) === [];
        }

        return $name === 'clean' && ($this->installed)(self::PURIFIER);
    }

    /**
     * __('key', ['name' => ...], 'pl'): a fixed key, replacements that are
     * all safe, and a fixed locale. The translation files belong to the app.
     *
     * @param  list<Expr>  $arguments
     */
    private function safeTranslation(array $arguments, string $code): bool
    {
        if ($arguments === [] || count($arguments) > 3 || ! $arguments[0] instanceof Scalar\String_) {
            return false;
        }

        if (isset($arguments[1]) && ! $this->safeArray($arguments[1], $code)) {
            return false;
        }

        return ! isset($arguments[2]) || $arguments[2] instanceof Scalar\String_;
    }

    private function safeArray(Expr $array, string $code): bool
    {
        if (! $array instanceof Expr\Array_) {
            return false;
        }

        // Items are null only in list() destructuring, never in an argument.
        foreach ($array->items as $item) {
            if ($item->unpack || ! $this->safe($item->value, $code)) {
                return false;
            }
        }

        return true;
    }

    private function returnsHtml(MethodCall|NullsafeMethodCall $call): bool
    {
        return $call->name instanceof Identifier && in_array($call->name->toLowerString(), self::HTML_METHODS, true);
    }

    /**
     * No arguments, or only literals such as links('pagination::tailwind').
     */
    private function hasFixedArguments(MethodCall|NullsafeMethodCall $call): bool
    {
        foreach ($call->getRawArgs() as $arg) {
            if (! $arg instanceof Arg || $arg->unpack || ! Ast::isLiteral($arg->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * $attributes, followed by methods that return the bag.
     */
    private function isAttributeBag(Expr $expr): bool
    {
        while ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
            $method = $expr->name instanceof Identifier ? $expr->name->toLowerString() : '';

            if (! in_array($method, self::BAG_METHODS, true) || ($method === 'merge' && ! $this->mergeEscapes($expr))) {
                return false;
            }

            $expr = $expr->var;
        }

        return $expr instanceof Variable && $expr->name === 'attributes';
    }

    /**
     * merge($attributeDefaults, $escape = true): false, or a value the check
     * cannot see, leaves the defaults unescaped. merge() escapes only string
     * defaults; objects such as str($q) or an HtmlString are printed as is.
     */
    private function mergeEscapes(MethodCall|NullsafeMethodCall $call): bool
    {
        $defaults = null;
        $escape = null;
        $position = 0;

        foreach ($call->getRawArgs() as $arg) {
            if (! $arg instanceof Arg || $arg->unpack) {
                return false;
            }

            if ($arg->name !== null) {
                $name = $arg->name->toLowerString();

                if ($name === 'escape') {
                    $escape = $arg->value;
                } elseif ($name === 'attributedefaults') {
                    $defaults = $arg->value;
                }

                continue;
            }

            if ($position === 0) {
                $defaults = $arg->value;
            } elseif ($position === 1) {
                $escape = $arg->value;
            }

            $position++;
        }

        if ($escape !== null && ! ($escape instanceof Expr\ConstFetch && $escape->name->toLowerString() === 'true')) {
            return false;
        }

        if (! $defaults instanceof Expr\Array_) {
            // No defaults, or an array the check cannot see: its values are taken to be strings.
            return true;
        }

        // Items are null only in list() destructuring, never in an argument.
        foreach ($defaults->items as $item) {
            if ($item->unpack || $this->mayBeObject($item->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a merge() default can be an object, which merge() does not
     * escape. Variables and properties are taken to hold strings.
     */
    private function mayBeObject(Expr $value): bool
    {
        if ($value instanceof Expr\New_ || $value instanceof Expr\Clone_ || $value instanceof Expr\Match_) {
            return true;
        }

        if ($value instanceof Expr\Ternary) {
            return $this->mayBeObject($value->if ?? $value->cond) || $this->mayBeObject($value->else);
        }

        if ($value instanceof BinaryOp\Coalesce) {
            return $this->mayBeObject($value->left) || $this->mayBeObject($value->right);
        }

        if ($value instanceof FuncCall) {
            return ! in_array(CodeIssue::functionName($value), self::STRING_FUNCTIONS, true);
        }

        return $value instanceof MethodCall || $value instanceof NullsafeMethodCall || $value instanceof StaticCall;
    }

    private function safeStaticCall(StaticCall $call): bool
    {
        if (! $call->class instanceof Name || ! $call->name instanceof Identifier) {
            return false;
        }

        $target = strtolower(ltrim($call->class->toString(), '\\')).'::'.$call->name->toLowerString();

        if (! array_key_exists($target, self::SAFE_STATIC_CALLS)) {
            return false;
        }

        $package = self::SAFE_STATIC_CALLS[$target];

        return $package === null || ($this->installed)($package);
    }

    private function isAtom(Expr $expr): bool
    {
        foreach (self::ATOMS as $class) {
            if ($expr instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function matches(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source text of a node, with whitespace normalized like the patterns.
     */
    private function text(Node $node, string $code): string
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();

        if ($start < 0 || $end < $start) {
            return '';
        }

        return self::normalize(substr($code, $start, $end - $start + 1));
    }

    private static function normalize(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($text));
    }
}
