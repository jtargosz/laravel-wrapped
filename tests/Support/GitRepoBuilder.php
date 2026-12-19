<?php

namespace Jtargosz\Wrapped\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Builds small repositories for tests, with fixed dates and a local author,
 * independent of the developer's own git config.
 */
final class GitRepoBuilder
{
    public const AUTHOR = 'Ada Lovelace';

    public const EMAIL = 'ada@example.com';

    private function __construct(private string $root) {}

    public static function create(string $root, string $branch = 'main'): self
    {
        if (! is_dir($root)) {
            mkdir($root, 0775, true);
        }

        $repository = new self($root);
        $repository->git(['init', '-q']);
        // Works on every git version, unlike "git init -b".
        $repository->git(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch]);
        $repository->git(['config', 'user.name', self::AUTHOR]);
        $repository->git(['config', 'user.email', self::EMAIL]);
        $repository->git(['config', 'commit.gpgsign', 'false']);
        $repository->git(['config', 'tag.gpgsign', 'false']);
        // Git for Windows turns on autocrlf system-wide; tests need exact bytes.
        $repository->git(['config', 'core.autocrlf', 'false']);
        // A folder that does not exist: no global hooks run in test repositories.
        $repository->git(['config', 'core.hooksPath', '.git/no-hooks']);

        return $repository;
    }

    public function root(): string
    {
        return $this->root;
    }

    public function path(string $relative = ''): string
    {
        if ($relative === '') {
            return $this->root;
        }

        return $this->root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * The top of the work tree exactly as git prints it, for comparisons.
     */
    public function toplevel(): string
    {
        return trim($this->git(['rev-parse', '--show-toplevel']));
    }

    /**
     * A file:// URL, so "git clone --depth" makes a real shallow clone.
     */
    public function fileUrl(): string
    {
        $path = str_replace('\\', '/', $this->root);

        return 'file://'.(str_starts_with($path, '/') ? '' : '/').$path;
    }

    public function write(string $file, string $contents): self
    {
        $path = $this->path($file);
        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        file_put_contents($path, $contents);

        return $this;
    }

    public function delete(string $file): self
    {
        @unlink($this->path($file));

        return $this;
    }

    public function move(string $from, string $to): self
    {
        $target = $this->path($to);

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }

        rename($this->path($from), $target);

        return $this;
    }

    /**
     * Commits the whole work tree and returns the commit hash.
     *
     * @param  string  $date  ISO 8601 with an offset, e.g. 2026-03-01T10:00:00+01:00
     */
    public function commit(
        string $message,
        string $date = '2026-03-01T10:00:00+01:00',
        ?string $author = null,
        ?string $email = null,
        ?string $committedAt = null,
    ): string {
        $this->git(['add', '-A']);

        // A message file instead of -m keeps newlines intact on every platform.
        $messageFile = $this->root.DIRECTORY_SEPARATOR.'.git'.DIRECTORY_SEPARATOR.'WRAPPED_TEST_MESSAGE';
        file_put_contents($messageFile, $message);

        $this->git(['commit', '-q', '--allow-empty', '--no-verify', '-F', $messageFile], [
            'GIT_AUTHOR_NAME' => $author ?? self::AUTHOR,
            'GIT_AUTHOR_EMAIL' => $email ?? self::EMAIL,
            'GIT_AUTHOR_DATE' => $date,
            'GIT_COMMITTER_NAME' => $author ?? self::AUTHOR,
            'GIT_COMMITTER_EMAIL' => $email ?? self::EMAIL,
            'GIT_COMMITTER_DATE' => $committedAt ?? $date,
        ]);

        @unlink($messageFile);

        return trim($this->git(['rev-parse', 'HEAD']));
    }

    public function branch(string $name): self
    {
        $this->git(['checkout', '-q', '-b', $name]);

        return $this;
    }

    public function checkout(string $name): self
    {
        $this->git(['checkout', '-q', $name]);

        return $this;
    }

    /**
     * A real merge commit (--no-ff) of $branch into the current branch.
     */
    public function merge(string $branch, string $date): string
    {
        $this->git(['merge', '-q', '--no-ff', '--no-verify', '-m', 'Merge branch '.$branch, $branch], [
            'GIT_AUTHOR_DATE' => $date,
            'GIT_COMMITTER_DATE' => $date,
        ]);

        return trim($this->git(['rev-parse', 'HEAD']));
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    public function git(array $arguments, array $env = []): string
    {
        return self::run($this->root, $arguments, $env);
    }

    /**
     * Runs git in any folder, for example to clone a builder repository.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    public static function run(string $directory, array $arguments, array $env = []): string
    {
        $process = new Process(['git', ...$arguments], $directory, $env + ['LC_ALL' => 'C'], null, 60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'git %s failed: %s',
                implode(' ', $arguments),
                trim($process->getErrorOutput()) ?: trim($process->getOutput())
            ));
        }

        return $process->getOutput();
    }
}
