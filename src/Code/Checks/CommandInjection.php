<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\StaticCall;

/**
 * Copied from laravel-scorecard (Checks\Security\CommandInjection); the check logic is
 * unchanged, the metadata is trimmed to what Wrapped shows.
 */
final class CommandInjection implements CodeCheck
{
    use ScansPhp;

    private const SHELL_FUNCTIONS = ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open'];

    private const ESCAPE_FUNCTIONS = ['escapeshellarg', 'escapeshellcmd'];

    private const LARAVEL_PROCESS = 'Illuminate\Support\Facades\Process';

    private const SYMFONY_PROCESS = 'Symfony\Component\Process\Process';

    public function id(): string
    {
        return 'command-injection';
    }

    public function label(): string
    {
        return 'command injection risk';
    }

    public function title(): string
    {
        return 'Shell commands escape their arguments';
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
        return 'A command string is run by the shell. A value pasted into it unescaped can add its own commands, for example "; rm -rf /", and run them on your server.';
    }

    public function needle(): string
    {
        // Backticks, the shell functions and the Laravel and Symfony Process calls.
        return '/`|\b(?:shell_)?exec\s*\(|\bsystem\s*\(|\bpassthru\s*\(|\bpopen\s*\(|\bproc_open\s*\(|process\s*::|facades\\\\process\b|fromshellcommandline/i';
    }

    public function fixSteps(): array
    {
        return [
            "Pass the command as an array, which skips the shell: `Process::run(['convert', \$path, 'out.png'])`.",
            "Or escape every value: `exec('convert '.escapeshellarg(\$path).' out.png')`.",
        ];
    }

    public function falsePositives(): array
    {
        return [
            'A value that the code checks against a fixed list, or that comes only from config, before it goes into the command.',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        $issues = $this->scanPhp($code, function (Node $node): ?string {
            if ($node instanceof ShellExec) {
                return Ast::isInterpolated($node) ? 'A backtick command contains an unescaped variable.' : null;
            }

            $label = $this->commandCall($node);

            if ($label === null) {
                return null;
            }

            /** @var FuncCall|MethodCall|StaticCall $node */
            $command = Ast::argument($node, 0);

            return $command !== null && Ast::isDynamicString($command, self::ESCAPE_FUNCTIONS)
                ? sprintf('%s() runs a shell command with an unescaped variable.', $label)
                : null;
        }, self::withoutUserInput());

        return $issues;
    }

    private function commandCall(Node $node): ?string
    {
        $function = Ast::functionName($node);

        if ($function !== null && in_array($function, self::SHELL_FUNCTIONS, true)) {
            return $function;
        }

        $method = Ast::methodName($node);
        $takesCommand = in_array($method, ['run', 'start', 'command'], true);

        if ($takesCommand && Ast::isStaticCallOn($node, [self::LARAVEL_PROCESS])) {
            return 'Process::'.$method;
        }

        // Process::path(base_path())->timeout(60)->run('...'), Process::command('...')->run()
        if ($takesCommand && $node instanceof MethodCall && $this->startsAtProcessFacade($node->var)) {
            return 'Process::'.$method;
        }

        if ($method === 'fromshellcommandline' && Ast::isStaticCallOn($node, [self::SYMFONY_PROCESS])) {
            return 'Process::fromShellCommandline';
        }

        return null;
    }

    private function startsAtProcessFacade(Expr $expr): bool
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof StaticCall && Ast::isStaticCallOn($expr, [self::LARAVEL_PROCESS]);
    }
}
