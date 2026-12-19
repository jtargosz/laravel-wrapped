<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Git\RepositoryState;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\TestCase;
use Symfony\Component\Process\Process;

final class RepositoryInspectorTest extends TestCase
{
    public function test_repository_with_commits_is_ready(): void
    {
        $repository = $this->repository();
        $repository->write('README.md', "# Shop\n");
        $sha = $repository->commit('Initial commit');
        $notes = new Notes;

        $info = $this->inspector($repository->root())->inspect($repository->root(), $notes);

        $this->assertSame(RepositoryState::Ready, $info->state);
        $this->assertTrue($info->hasHistory());
        $this->assertSame($sha, $info->head);
        $this->assertSame(substr($sha, 0, 7), $info->shortHead());
        $this->assertSame('main', $info->branch);
        $this->assertSame('', $info->prefix);
        $this->assertSame($repository->toplevel(), $info->root);
        $this->assertFalse($info->shallow);
        $this->assertCount(0, $notes);
    }

    public function test_app_in_a_subfolder_of_a_monorepo_has_a_prefix(): void
    {
        $repository = $this->repository();
        $repository->write('README.md', "monorepo\n");
        $repository->write('apps/api/composer.json', '{"name": "acme/api"}');
        $repository->commit('Monorepo');

        $info = $this->inspector($repository->root())->inspect($repository->path('apps/api'), new Notes);

        $this->assertSame(RepositoryState::Ready, $info->state);
        $this->assertSame('apps/api/', $info->prefix);
        $this->assertSame($repository->toplevel(), $info->root);
    }

    public function test_shallow_clone_is_detected_with_a_note(): void
    {
        $repository = $this->repository();

        foreach ([1, 2, 3] as $month) {
            $repository->write("notes-{$month}.txt", "month {$month}\n");
            $repository->commit("Commit {$month}", sprintf('2026-0%d-01T10:00:00+00:00', $month));
        }

        $base = $this->temporaryDirectory();
        $clone = $base.DIRECTORY_SEPARATOR.'clone';
        GitRepoBuilder::run($base, ['clone', '-q', '--depth', '1', $repository->fileUrl(), $clone]);
        $notes = new Notes;

        $info = $this->inspector($base)->inspect($clone, $notes);

        $this->assertSame(RepositoryState::Ready, $info->state);
        $this->assertTrue($info->shallow);
        $this->assertTrue($notes->has('shallow-clone'));
        $this->assertStringContainsString('git fetch --unshallow', (string) $notes->all()[0]->hint);
    }

    public function test_folder_without_a_repository_gives_a_note(): void
    {
        $directory = $this->temporaryDirectory();
        $notes = new Notes;

        $info = $this->inspector(dirname($directory))->inspect($directory, $notes);

        $this->assertSame(RepositoryState::NotARepository, $info->state);
        $this->assertFalse($info->hasHistory());
        $this->assertNull($info->root);
        $this->assertTrue($notes->has('not-a-repository'));
    }

    public function test_repository_without_commits_gives_a_note(): void
    {
        $repository = $this->repository('trunk');
        $notes = new Notes;

        $info = $this->inspector($repository->root())->inspect($repository->root(), $notes);

        $this->assertSame(RepositoryState::Empty, $info->state);
        $this->assertNull($info->head);
        $this->assertSame('trunk', $info->branch);
        $this->assertTrue($notes->has('empty-repository'));
    }

    public function test_missing_git_gives_a_note(): void
    {
        $directory = $this->temporaryDirectory();
        $notes = new Notes;
        $missing = $directory.DIRECTORY_SEPARATOR.'no-such-git';

        $info = (new RepositoryInspector(new Git($missing)))->inspect($directory, $notes);

        $this->assertSame(RepositoryState::GitMissing, $info->state);
        $this->assertTrue($notes->has('git-missing'));
    }

    public function test_folder_owned_by_another_user_gives_a_safe_directory_hint(): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || ! function_exists('posix_getuid') || posix_getuid() !== 0) {
            $this->markTestSkipped('Needs root on Linux to give the folder to another user; GitErrorsTest covers the messages everywhere.');
        }

        $repository = $this->repository();
        $repository->write('README.md', "# Shop\n");
        $repository->commit('Initial commit');
        (new Process(['chown', '-R', '65534:65534', $repository->root()]))->mustRun();

        // Without the system and global config, the container's
        // safe.directory=* no longer applies.
        $home = $this->temporaryDirectory();
        file_put_contents($home.'/.gitconfig', '');
        $git = $this->isolatedGit(dirname($repository->root()), [
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => $home.'/.gitconfig',
            'HOME' => $home,
        ]);
        $notes = new Notes;

        $info = (new RepositoryInspector($git))->inspect($repository->root(), $notes);

        $this->assertSame(RepositoryState::DubiousOwnership, $info->state);
        $this->assertTrue($notes->has('dubious-ownership'));
        $this->assertStringContainsString(
            'git config --global --add safe.directory '.$repository->root(),
            (string) $notes->all()[0]->hint
        );
    }

    private function inspector(string $ceiling): RepositoryInspector
    {
        return new RepositoryInspector($this->isolatedGit(dirname($ceiling)));
    }
}
