<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;

/**
 * Copied from laravel-scorecard (Checks\Security\MassAssignmentRequestAll); the check logic is
 * unchanged, the metadata is trimmed to what Wrapped shows.
 */
final class MassAssignmentRequestAll implements CodeCheck
{
    use ScansPhp;

    /** Method name and the positions of the arguments that become attributes. */
    private const METHODS = [
        'create' => ['create', [0]], 'update' => ['update', [0]], 'fill' => ['fill', [0]], 'make' => ['make', [0]],
        'insert' => ['insert', [0]], 'updateorcreate' => ['updateOrCreate', [0, 1]], 'firstorcreate' => ['firstOrCreate', [0, 1]],
        'firstornew' => ['firstOrNew', [0, 1]], 'updateorinsert' => ['updateOrInsert', [0, 1]],
    ];

    /**
     * Classes with a make() or create() that does not fill a model:
     * validators, requests made for internal calls, and collections.
     */
    private const NOT_MODELS = [
        'Validator', 'Illuminate\Support\Facades\Validator',
        'Request', 'Illuminate\Support\Facades\Request', 'Illuminate\Http\Request', 'Symfony\Component\HttpFoundation\Request',
        'Illuminate\Support\Collection', 'Illuminate\Support\LazyCollection', 'Illuminate\Database\Eloquent\Collection',
    ];

    public function id(): string
    {
        return 'mass-assignment-request-all';
    }

    public function label(): string
    {
        return 'mass assignment risk';
    }

    public function title(): string
    {
        return 'Models are filled with validated fields only';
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
        return 'With $request->all() every field a user sends reaches the model. If a column such as is_admin or role is fillable, or the model has an empty $guarded, users can set it themselves.';
    }

    public function needle(): string
    {
        // $request, $req, $this->request, request() and the Request facade.
        return '/\$req|request/i';
    }

    public function fixSteps(): array
    {
        return [
            'Validate the input and pass only the validated fields: `User::create($request->validated())` with a Form Request, or `$request->validate([...])`.',
            'Or list the fields you accept: `$request->only([\'name\', \'email\'])`.',
        ];
    }

    public function falsePositives(): array
    {
        return [
            'A model whose $fillable lists only safe columns. It is still reported, because adding a column to $fillable later would open it.',
            'A create() or update() method of your own class with the same name as the Eloquent one.',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        $issues = $this->scanPhp($code, static function (Node $node): ?string {
            $method = Ast::methodName($node);

            if ($method === null || ! isset(self::METHODS[$method]) || self::isNotAModel($node)) {
                return null;
            }

            [$name, $positions] = self::METHODS[$method];

            foreach ($positions as $position) {
                $argument = Ast::argument($node, $position);

                if ($argument !== null && Ast::isRequestAll($argument)) {
                    return sprintf('%s() gets every field of the request.', $name);
                }
            }

            return null;
        });

        return $issues;
    }

    /**
     * Validator::make($request->all(), $rules), validator()->make(...),
     * Request::create($uri, 'POST', $request->all()) and calls on $this,
     * such as the create(array $data) method of the Laravel UI
     * RegisterController, which picks the fields itself.
     */
    private static function isNotAModel(Node $node): bool
    {
        if ($node instanceof Node\Expr\StaticCall) {
            return Ast::isStaticCallOn($node, self::NOT_MODELS);
        }

        if (! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\NullsafeMethodCall) {
            return false;
        }

        $target = $node->var;

        if ($target instanceof Node\Expr\Variable) {
            return $target->name === 'this' || $target->name === 'validator';
        }

        if ($target instanceof Node\Expr\PropertyFetch && $target->name instanceof Node\Identifier) {
            return $target->name->toLowerString() === 'validator';
        }

        return Ast::functionName($target) === 'validator';
    }
}
