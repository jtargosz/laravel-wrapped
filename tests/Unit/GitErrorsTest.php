<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Git\GitResult;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Git\RepositoryState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Git's messages recorded from real runs, so the checks also hold on
 * machines where a case cannot be reproduced (e.g. ownership on Windows).
 */
final class GitErrorsTest extends TestCase
{
    #[DataProvider('messages')]
    public function test_git_messages_are_recognized(string $stderr, RepositoryState $state, ?string $untrusted): void
    {
        $this->assertSame($state, RepositoryInspector::classify($stderr));
        $this->assertSame($untrusted, RepositoryInspector::untrustedPath($stderr));
    }

    /**
     * @return array<string, array{string, RepositoryState, string|null}>
     */
    public static function messages(): array
    {
        return [
            'not a repository' => [
                "fatal: not a git repository (or any of the parent directories): .git\n",
                RepositoryState::NotARepository,
                null,
            ],
            'not a repository below a ceiling' => [
                "fatal: not a git repository (or any parent up to mount point /)\nStopping at filesystem boundary (GIT_DISCOVERY_ACROSS_FILESYSTEM not set).\n",
                RepositoryState::NotARepository,
                null,
            ],
            'dubious ownership, git 2.36+' => [
                "fatal: detected dubious ownership in repository at '/var/www/html'\nTo add an exception for this directory, call:\n\n\tgit config --global --add safe.directory /var/www/html\n",
                RepositoryState::DubiousOwnership,
                '/var/www/html',
            ],
            'dubious ownership on Windows' => [
                "fatal: detected dubious ownership in repository at 'C:/Users/dev/projects/shop'\n'C:/Users/dev/projects/shop' is owned by:\n\tBUILTIN/Administrators (S-1-5-32-544)\nbut the current user is:\n\tDEV/dev (S-1-5-21-1)\n",
                RepositoryState::DubiousOwnership,
                'C:/Users/dev/projects/shop',
            ],
            'unsafe repository, git 2.35.2' => [
                "fatal: unsafe repository ('/app' is owned by someone else)\nTo add an exception for this directory, call:\n\n\tgit config --global --add safe.directory /app\n",
                RepositoryState::DubiousOwnership,
                '/app',
            ],
            'inside the .git folder' => [
                "fatal: this operation must be run in a work tree\n",
                RepositoryState::Failed,
                null,
            ],
        ];
    }

    public function test_first_error_line_skips_blank_lines(): void
    {
        $result = new GitResult(128, '', "\n\nfatal: bad object HEAD\nmore\n");

        $this->assertSame('fatal: bad object HEAD', $result->firstErrorLine());
        $this->assertSame('git exited with code 3', (new GitResult(3, '', ''))->firstErrorLine());
    }
}
