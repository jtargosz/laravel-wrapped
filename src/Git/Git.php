<?php

namespace Jtargosz\Wrapped\Git;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs git with an argument array, never through a shell string, so paths
 * and revisions from the repository cannot inject commands.
 */
class Git
{
    /**
     * Stable, parseable output whatever the user's git config says:
     * raw UTF-8 paths, no colors and commit messages in UTF-8.
     */
    private const STABLE_OUTPUT = [
        '-c', 'core.quotepath=off',
        '-c', 'color.ui=never',
        '-c', 'i18n.logOutputEncoding=UTF-8',
    ];

    private ?string $executable = null;

    private bool $searched = false;

    /**
     * @param  array<string, string|false>  $env  extra environment, false removes a variable
     */
    public function __construct(
        private string $binary = 'git',
        private array $env = [],
        private ?float $timeout = 120.0,
    ) {}

    public function available(): bool
    {
        return $this->executable() !== null;
    }

    public function executable(): ?string
    {
        if (! $this->searched) {
            $this->searched = true;
            $this->executable = $this->find();
        }

        return $this->executable;
    }

    /**
     * Runs git in $directory and waits for it.
     *
     * @param  list<string>  $arguments
     */
    public function run(string $directory, array $arguments, ?float $timeout = null): GitResult
    {
        $process = $this->process($directory, $arguments, $timeout);
        $process->run();

        return new GitResult($process->getExitCode() ?? -1, $process->getOutput(), $process->getErrorOutput());
    }

    /**
     * A git process that is not started yet, for streaming long output.
     *
     * @param  list<string>  $arguments
     */
    public function process(string $directory, array $arguments, ?float $timeout = null): Process
    {
        $executable = $this->executable();

        if ($executable === null) {
            throw new GitUnavailable(sprintf('Git was not found (looked for "%s").', $this->binary));
        }

        return new Process(
            [$executable, ...self::STABLE_OUTPUT, ...$arguments],
            $directory,
            $this->environment(),
            null,
            $timeout ?? $this->timeout,
        );
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        return array_merge([
            // English messages, so errors such as "dubious ownership" can be recognized.
            'LC_ALL' => 'C',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_PAGER' => 'cat',
            'PAGER' => 'cat',
            // Reading must not take index locks that would block the user's own git.
            'GIT_OPTIONAL_LOCKS' => '0',
        ], $this->env);
    }

    private function find(): ?string
    {
        if (str_contains($this->binary, '/') || str_contains($this->binary, '\\')) {
            return is_file($this->binary) ? $this->binary : null;
        }

        return (new ExecutableFinder)->find($this->binary);
    }
}
