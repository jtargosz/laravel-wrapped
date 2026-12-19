<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use Jtargosz\Wrapped\Code\SourceFile;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;

/**
 * Copied from laravel-scorecard (Checks\Security\UnguardedMassAssignment); the check logic is
 * unchanged, the metadata is trimmed to what Wrapped shows.
 */
final class UnguardedMassAssignment implements CodeCheck
{
    use ScansPhp;

    private const FORCE_METHODS = ['forcefill' => 'forceFill', 'forcecreate' => 'forceCreate'];

    /** Seeders and factories may unguard models, they never see user input. */
    private const UNGUARD_ALLOWED_IN = ['database/', 'tests/'];

    public function id(): string
    {
        return 'unguarded-mass-assignment';
    }

    public function label(): string
    {
        return 'unguarded mass assignment';
    }

    public function title(): string
    {
        return 'Mass assignment protection is not switched off for user input';
    }

    public function severity(): string
    {
        return 'high';
    }

    public function precision(): string
    {
        return 'high';
    }

    public function why(): string
    {
        return 'forceFill(), forceCreate() and Model::unguard() skip $fillable and $guarded. Combined with request data, users can write any column, for example make themselves an admin.';
    }

    public function needle(): string
    {
        return '/unguard|forcefill|forcecreate/i';
    }

    public function fixSteps(): array
    {
        return [
            'Use fill() or create() with validated fields instead: `$user->fill($request->validated())`.',
            'Keep forceFill() for values your code sets itself, such as `forceFill([\'email_verified_at\' => now()])`.',
            'Remove Model::unguard() from application code. In seeders, wrap the code in Model::unguarded(fn () => ...).',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        $issues = $this->scanPhp($code, static function (Node $node, SourceFile $file): ?string {
            $method = Ast::methodName($node);

            if ($method === 'unguard' && $node instanceof StaticCall) {
                foreach (self::UNGUARD_ALLOWED_IN as $directory) {
                    if (str_starts_with($file->path, $directory)) {
                        return null;
                    }
                }

                return 'Model::unguard() switches off mass assignment protection for every model.';
            }

            if ($method === null || ! isset(self::FORCE_METHODS[$method])) {
                return null;
            }

            foreach (Ast::arguments($node) as $argument) {
                if (Ast::isRequestAll($argument)) {
                    return sprintf('%s() writes every field of the request, ignoring $fillable and $guarded.', self::FORCE_METHODS[$method]);
                }
            }

            return null;
        });

        return $issues;
    }
}
