<?php

namespace Jtargosz\Wrapped\Git;

use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Finds the repository around a folder and explains, as notes, why there
 * may be no history: no git, no repository, a folder git does not trust,
 * a shallow clone or no commits yet.
 */
final class RepositoryInspector
{
    public function __construct(private Git $git) {}

    public function inspect(string $directory, Notes $notes): RepositoryInfo
    {
        if (! $this->git->available()) {
            $notes->add(Note::warning(
                'git-missing',
                'Git was not found, so there is no history to summarize.',
                'Install Git, or set its full path in config/wrapped.php (git.binary) or WRAPPED_GIT_BINARY.'
            ));

            return new RepositoryInfo(RepositoryState::GitMissing, $directory);
        }

        $top = $this->git->run($directory, ['rev-parse', '--show-toplevel']);

        if (! $top->successful()) {
            return $this->failure($directory, $top, $notes);
        }

        $root = $top->trimmed();
        $prefix = $this->git->run($directory, ['rev-parse', '--show-prefix'])->trimmed();
        $shallow = $this->git->run($directory, ['rev-parse', '--is-shallow-repository'])->trimmed() === 'true';
        $head = $this->git->run($directory, ['rev-parse', '--verify', '--quiet', 'HEAD^{commit}']);
        $branch = $this->git->run($directory, ['symbolic-ref', '--short', '--quiet', 'HEAD']);
        $branchName = $branch->successful() && $branch->trimmed() !== '' ? $branch->trimmed() : null;

        if ($shallow) {
            $notes->add(Note::warning(
                'shallow-clone',
                'This is a shallow clone, so older commits are missing and the numbers will be too low.',
                'Fetch the full history with: git fetch --unshallow'
            ));
        }

        if (! $head->successful() || $head->trimmed() === '') {
            $notes->add(Note::info('empty-repository', 'The repository has no commits yet.'));

            return new RepositoryInfo(RepositoryState::Empty, $directory, $root, $prefix, null, $branchName, $shallow);
        }

        return new RepositoryInfo(RepositoryState::Ready, $directory, $root, $prefix, $head->trimmed(), $branchName, $shallow);
    }

    /**
     * Recognizes git's own messages. Git runs with LC_ALL=C, so they are English.
     */
    public static function classify(string $errorOutput): RepositoryState
    {
        $message = strtolower($errorOutput);

        if (str_contains($message, 'dubious ownership') || str_contains($message, 'unsafe repository')) {
            return RepositoryState::DubiousOwnership;
        }

        if (str_contains($message, 'not a git repository')) {
            return RepositoryState::NotARepository;
        }

        return RepositoryState::Failed;
    }

    /**
     * The folder git does not trust, taken from its message.
     */
    public static function untrustedPath(string $errorOutput): ?string
    {
        // git 2.36+: detected dubious ownership in repository at '/app'
        // git 2.35.2: unsafe repository ('/app' is owned by someone else)
        if (preg_match("/(?:repository at|unsafe repository \\()\\s*'([^']+)'/i", $errorOutput, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function failure(string $directory, GitResult $result, Notes $notes): RepositoryInfo
    {
        $state = self::classify($result->errorOutput);

        if ($state === RepositoryState::NotARepository) {
            $notes->add(Note::warning(
                'not-a-repository',
                sprintf('%s is not inside a Git repository, so there is no history to summarize.', $directory),
                'Run the command in your project, or pass --path=/path/to/repository.'
            ));

            return new RepositoryInfo($state, $directory);
        }

        if ($state === RepositoryState::DubiousOwnership) {
            $path = self::untrustedPath($result->errorOutput) ?? str_replace('\\', '/', $directory);

            $notes->add(Note::warning(
                'dubious-ownership',
                sprintf('Git refuses to read %s because the folder belongs to another user. This often happens in Docker and Sail.', $path),
                sprintf('If you trust this folder, run: git config --global --add safe.directory %s', $path)
            ));

            return new RepositoryInfo($state, $directory, error: $result->firstErrorLine());
        }

        $notes->add(Note::warning(
            'git-failed',
            sprintf('Git could not read %s: %s', $directory, $result->firstErrorLine())
        ));

        return new RepositoryInfo($state, $directory, error: $result->firstErrorLine());
    }
}
