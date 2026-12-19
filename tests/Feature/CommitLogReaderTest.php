<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\Commit;
use Jtargosz\Wrapped\Git\CommitLogReader;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\TestCase;
use Symfony\Component\Process\Process;

final class CommitLogReaderTest extends TestCase
{
    public function test_unicode_emoji_and_crlf_survive(): void
    {
        $repository = $this->repository();
        $repository->write('docs/żółw 🐢.md', "# Żółw\r\n\r\nTekst 🚀\r\n");
        $sha = $repository->commit("Dodaj żółwia 🐢\r\n\r\nOpis z CRLF\r\n", '2026-04-01T12:00:00+02:00', 'Łucja Żółć', 'Lucja@Example.com');

        $commits = $this->commits($repository);

        $this->assertCount(1, $commits);
        $this->assertSame($sha, $commits[0]->sha);
        $this->assertSame('Łucja Żółć', $commits[0]->authorName);
        $this->assertSame('lucja@example.com', $commits[0]->authorEmail);
        $this->assertSame('Dodaj żółwia 🐢', $commits[0]->subject);
        $this->assertSame([['path' => 'docs/żółw 🐢.md', 'added' => 3, 'deleted' => 0]], $commits[0]->files);
    }

    public function test_binary_files_have_no_line_counts(): void
    {
        $repository = $this->repository();
        $repository->write('public/logo.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01");
        $repository->write('README.md', "logo\n");
        $repository->commit('Add the logo', '2026-04-01T12:00:00+02:00');

        $files = $this->commits($repository)[0]->files;
        usort($files, static fn (array $a, array $b): int => $a['path'] <=> $b['path']);

        $this->assertSame([
            ['path' => 'README.md', 'added' => 1, 'deleted' => 0],
            ['path' => 'public/logo.png', 'added' => null, 'deleted' => null],
        ], $files);
    }

    public function test_co_authors_are_read_from_trailers_anywhere_in_the_body(): void
    {
        $repository = $this->repository();
        $repository->write('a.txt', "a\n");
        $repository->commit(implode("\n", [
            'Squashed feature (#12)',
            '',
            '* first step',
            '',
            'Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>',
            '',
            '* second step',
            '',
            'co-authored-by: Cursor <CursorAgent@cursor.com>',
            'Co-authored-by: Claude <noreply@anthropic.com>',
            'Not a trailer: Co-authored-by: Mallory <mallory@example.com> in prose',
        ]), '2026-04-01T12:00:00+02:00');

        $this->assertSame([
            ['name' => 'Claude Opus 5.5', 'email' => 'noreply@anthropic.com'],
            ['name' => 'Cursor', 'email' => 'cursoragent@cursor.com'],
        ], $this->commits($repository)[0]->coAuthors);
    }

    public function test_the_authors_own_calendar_day_decides_the_period(): void
    {
        $repository = $this->repository();
        $repository->write('a.txt', "1\n");
        // 07:59 UTC on 1 January 2026, but still 2025 in California.
        $repository->commit('Late in California', '2025-12-31T23:59:00-08:00');
        $repository->write('a.txt', "2\n");
        $inside = $repository->commit('New Year\'s Eve in Warsaw', '2026-12-31T23:30:00+01:00');
        $repository->write('a.txt', "3\n");
        // 23:30 UTC on 31 December 2026, but already 2027 in Warsaw.
        $repository->commit('Just after midnight in Warsaw', '2027-01-01T00:30:00+01:00');

        $commits = $this->commits($repository);

        $this->assertSame([$inside], array_map(static fn (Commit $commit): string => $commit->sha, $commits));
        $this->assertSame('2026-12-31', $commits[0]->localDate());
        $this->assertSame('23', $commits[0]->authoredAt->format('H'));
    }

    public function test_commits_rebased_after_the_period_still_count(): void
    {
        $repository = $this->repository();
        $repository->write('a.txt', "1\n");
        $sha = $repository->commit('Written before Christmas', '2026-12-20T10:00:00+01:00', committedAt: '2027-01-20T10:00:00+01:00');

        $this->assertSame([$sha], array_map(static fn (Commit $commit): string => $commit->sha, $this->commits($repository)));
    }

    public function test_mailmap_merges_identities(): void
    {
        $repository = $this->repository();
        $repository->write('.mailmap', "Ada Lovelace <ada@example.com> <ada.old@example.org>\n");
        $repository->commit('Old address', '2026-02-01T10:00:00+01:00', 'ada', 'ada.old@example.org');

        $commit = $this->commits($repository)[0];

        $this->assertSame('Ada Lovelace', $commit->authorName);
        $this->assertSame('ada@example.com', $commit->authorEmail);
    }

    public function test_merge_commits_are_skipped(): void
    {
        $repository = $this->repository();
        $repository->write('a.txt', "1\n");
        $repository->commit('Start', '2026-02-01T10:00:00+01:00');
        $repository->branch('feature');
        $repository->write('b.txt', "feature\n");
        $feature = $repository->commit('Feature work', '2026-02-02T10:00:00+01:00');
        $repository->checkout('main');
        $repository->write('a.txt', "2\n");
        $repository->commit('Main work', '2026-02-03T10:00:00+01:00');
        $repository->merge('feature', '2026-02-04T10:00:00+01:00');

        $subjects = array_map(static fn (Commit $commit): string => $commit->subject, $this->commits($repository));

        $this->assertSame(['Main work', 'Feature work', 'Start'], $subjects);
        $this->assertContains($feature, array_map(static fn (Commit $commit): string => $commit->sha, $this->commits($repository)));
    }

    public function test_app_in_a_subfolder_reads_only_its_own_commits_and_paths(): void
    {
        $repository = $this->repository();
        $repository->write('apps/api/routes.php', "<?php\n");
        $repository->commit('API routes', '2026-02-01T10:00:00+01:00');
        $repository->write('apps/web/index.php', "<?php\n");
        $repository->commit('Web page', '2026-02-02T10:00:00+01:00');
        $repository->write('apps/api/routes.php', "<?php\n// v2\n");
        $repository->write('apps/web/index.php', "<?php\n// v2\n");
        $repository->commit('Both apps', '2026-02-03T10:00:00+01:00');

        $commits = $this->commits($repository, 'apps/api');

        $this->assertSame(['Both apps', 'API routes'], array_map(static fn (Commit $commit): string => $commit->subject, $commits));
        $this->assertSame([['path' => 'routes.php', 'added' => 1, 'deleted' => 0]], $commits[0]->files);
    }

    public function test_repository_with_thousands_of_commits_streams(): void
    {
        $repository = $this->repository();
        $repository->write('a.txt', "0\n");
        $repository->commit('Start', '2026-01-01T10:00:00+01:00');

        // fast-import writes many commits quickly.
        $stream = '';

        for ($i = 1; $i <= 1500; $i++) {
            $time = strtotime('2026-01-02 10:00:00 UTC') + $i * 3600;
            $content = "line {$i}\n";
            $message = "Commit {$i}";
            $stream .= "commit refs/heads/main\n";
            $stream .= "author Ada Lovelace <ada@example.com> {$time} +0000\n";
            $stream .= "committer Ada Lovelace <ada@example.com> {$time} +0000\n";
            $stream .= 'data '.strlen($message)."\n{$message}\n";
            $stream .= $i === 1 ? "from refs/heads/main^0\n" : '';
            $stream .= 'M 100644 inline a.txt'."\n".'data '.strlen($content)."\n{$content}\n";
        }

        $process = new Process(['git', 'fast-import', '--quiet'], $repository->root(), null, $stream, 120);
        $process->mustRun();

        $commits = $this->commits($repository);

        $this->assertCount(1501, $commits);
        $this->assertSame('Commit 1500', $commits[0]->subject);
    }

    /**
     * @return list<Commit>
     */
    private function commits(GitRepoBuilder $repository, string $folder = ''): array
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $directory = $folder === '' ? $repository->root() : $repository->path($folder);
        $info = (new RepositoryInspector($git))->inspect($directory, new Notes);
        $this->assertInstanceOf(RepositoryInfo::class, $info);

        $period = (new PeriodResolver(FixedClock::at('2027-01-10 12:00:00')))->resolve();

        return iterator_to_array((new CommitLogReader($git))->commits($info, $period), false);
    }
}
