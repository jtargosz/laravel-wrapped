<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\Automation;
use Jtargosz\Wrapped\Git\CommitLogReader;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\ActivitySection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\TestCase;

final class ActivitySectionTest extends TestCase
{
    public function test_a_year_of_commits_is_counted(): void
    {
        $repository = $this->shop();

        $result = $this->activity($repository);
        $data = $result->data;

        $this->assertSame(SectionStatus::Ok, $result->status);
        // Dependabot's commit is counted under bots only.
        $this->assertSame(4, $data['commits']);
        $this->assertSame(5, $data['allCommits']);
        $this->assertSame(4, $data['activeDays']);
        $this->assertSame(2, $data['people']);
        $this->assertSame([
            ['name' => 'Ada Lovelace', 'commits' => 3, 'lines' => 113],
            ['name' => 'Bob Builder', 'commits' => 1, 'lines' => 5],
        ], $data['peopleList']);
        // composer.lock is left out of line counts.
        $this->assertSame(['added' => 117, 'deleted' => 1], $data['lines']);
        $this->assertCount(12, $data['months']);
        $this->assertSame(3, $data['months']['2026-03']);
        $this->assertSame(['month' => '2026-03', 'commits' => 3], $data['busiestMonth']);
        $this->assertSame(1, $data['heatmap'][0][9], 'Monday 09:00');
        $this->assertSame(1, $data['heatmap'][2][2], 'Wednesday 02:00');
        $this->assertSame(0, $data['heatmap'][5][11], 'the bot on Saturday 11:00 is not in the rhythm');
        $this->assertSame(1, $data['nights']);
        $this->assertSame(1, $data['weekends']);
        $this->assertSame(['days' => 3, 'from' => '2026-03-02', 'to' => '2026-03-04'], $data['streak']);
        $this->assertSame(['days' => 66, 'from' => '2026-03-05', 'to' => '2026-05-09'], $data['longestBreak']);
        $this->assertSame('Add the shop page', $data['biggestCommit']['subject']);
        $this->assertSame(100, $data['biggestCommit']['lines']);
        $this->assertSame([
            ['path' => 'app/Models/Order.php', 'commits' => 2],
            ['path' => 'resources/views/shop.blade.php', 'commits' => 1],
            ['path' => 'tests/OrderTest.php', 'commits' => 1],
        ], $data['topFiles']);
        $this->assertSame(['commits' => 1, 'share' => 0.25, 'agents' => ['Claude Code' => 1]], $data['ai']);
        $this->assertSame(['commits' => 1, 'dependencyCommits' => 1, 'byName' => ['Dependabot' => 1]], $data['bots']);
        $this->assertSame('2026-03-02', $data['firstCommit']['date']);
        $this->assertSame('2026-05-10', $data['lastCommit']['date']);
        $this->assertSame('2025-12-31', $data['birthday']['date']);
        $this->assertFalse($data['birthday']['shallow']);
    }

    public function test_repository_without_commits_is_skipped(): void
    {
        $repository = $this->repository();

        $result = $this->activity($repository);

        $this->assertSame(SectionStatus::Skipped, $result->status);
        $this->assertSame('no-history', $result->notes[0]['code']);
    }

    public function test_period_without_commits_has_zeros_and_a_note(): void
    {
        $repository = $this->repository();
        $repository->write('a.txt', "a\n");
        $repository->commit('Old work', '2024-05-01T10:00:00+02:00');

        $result = $this->activity($repository);

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertSame(0, $result->data['commits']);
        $this->assertNull($result->data['streak']);
        $this->assertNull($result->data['biggestCommit']);
        $this->assertSame(0.0, $result->data['ai']['share']);
        $this->assertSame('no-commits-in-period', $result->notes[0]['code']);
        $this->assertSame('2024-05-01', $result->data['birthday']['date']);
    }

    public function test_streak_runs_across_months(): void
    {
        $repository = $this->repository();

        foreach (['2026-01-30', '2026-01-31', '2026-02-01', '2026-02-02', '2026-02-10'] as $i => $day) {
            $repository->write('a.txt', "{$i}\n");
            $repository->commit("Day {$day}", $day.'T10:00:00+01:00');
        }

        $data = $this->activity($repository)->data;

        $this->assertSame(['days' => 4, 'from' => '2026-01-30', 'to' => '2026-02-02'], $data['streak']);
        $this->assertSame(['days' => 7, 'from' => '2026-02-03', 'to' => '2026-02-09'], $data['longestBreak']);
    }

    /**
     * 2026 in a small shop: one commit in December 2025, five in 2026.
     */
    private function shop(): GitRepoBuilder
    {
        $repository = $this->repository();
        $repository->write('README.md', "# Shop\n");
        $repository->commit('Start the shop', '2025-12-31T10:00:00+01:00');

        $order = array_map(static fn (int $i): string => "// line {$i}", range(1, 9));
        $repository->write('app/Models/Order.php', "<?php\n".implode("\n", $order)."\n");
        $repository->write('composer.lock', str_repeat("{}\n", 500));
        $repository->commit('Add orders', '2026-03-02T09:00:00+01:00');

        $order[8] = '// line 9, changed';
        $order[] = '// line 10';
        $repository->write('app/Models/Order.php', "<?php\n".implode("\n", $order)."\n");
        $repository->commit('Order totals', '2026-03-03T23:30:00+01:00');

        $repository->write('tests/OrderTest.php', "<?php\n\n// 1\n// 2\n// 3\n");
        $repository->commit(
            "Test orders\n\nCo-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>",
            '2026-03-04T02:15:00+01:00',
            'Bob Builder',
            'bob@example.com'
        );

        $repository->write('composer.lock', str_repeat("{}\n", 501));
        $repository->commit(
            'Bump laravel/framework',
            '2026-03-07T11:00:00+01:00',
            'dependabot[bot]',
            '49699333+dependabot[bot]@users.noreply.github.com'
        );

        $repository->write('resources/views/shop.blade.php', str_repeat("<p>shop</p>\n", 100));
        $repository->commit('Add the shop page', '2026-05-10T15:00:00+02:00');

        return $repository;
    }

    private function activity(GitRepoBuilder $repository): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $info = (new RepositoryInspector($git))->inspect($repository->root(), new Notes);
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve();
        $section = new ActivitySection($git, new CommitLogReader($git), Automation::fromFile());

        return $section->run(new SectionContext($period, $info, $clock, new Snapshot('2026', 'test', [])));
    }
}
