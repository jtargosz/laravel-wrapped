<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Dependencies\LockHistory;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\DependenciesSection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\TestCase;

final class DependenciesSectionTest extends TestCase
{
    public function test_laravel_upgrade_and_major_versions_of_direct_packages(): void
    {
        $repository = $this->repository();
        $repository->write('composer.json', Locks::composerJson(['laravel/framework' => '^12.0', 'laravel/ui' => '^4.6']));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v12.40.0', 'laravel/ui' => 'v4.6.0', 'symfony/console' => 'v7.3.0']));
        $repository->write('package.json', Locks::packageJson(['tailwindcss' => '^3.4', 'vite' => '^7.0']));
        $repository->write('package-lock.json', Locks::npm(['node_modules/tailwindcss' => '3.4.17', 'node_modules/vite' => '7.1.0']));
        $repository->commit('Last year', '2025-11-03T10:00:00+01:00');

        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v12.53.0', 'laravel/ui' => 'v4.6.0', 'symfony/console' => 'v7.3.0']));
        $repository->commit('composer update', '2026-02-11T10:00:00+01:00');

        $repository->write('composer.json', Locks::composerJson(['laravel/framework' => '^13.0', 'laravel/pulse' => '^1.4']));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.0.0', 'laravel/pulse' => 'v1.4.0', 'symfony/console' => 'v8.0.0']));
        $repository->commit('Laravel 13', '2026-03-20T16:00:00+01:00');

        $repository->write('package.json', Locks::packageJson(['tailwindcss' => '^4.0', 'vite' => '^7.0']));
        $repository->write('package-lock.json', Locks::npm(['node_modules/tailwindcss' => '4.0.0', 'node_modules/vite' => '7.1.0']));
        $repository->commit('Tailwind 4', '2026-04-02T10:00:00+02:00');

        $result = $this->section($repository);
        $data = $result->data;

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertSame([
            'start' => '12.40.0',
            'end' => '13.0.0',
            'updates' => 2,
            'majorUpgrades' => [['from' => 12, 'to' => 13, 'fromVersion' => '12.53.0', 'toVersion' => '13.0.0', 'date' => '2026-03-20']],
        ], $data['laravel']);
        $this->assertSame(['constraint' => '^8.2', 'platform' => null], $data['php']);

        $this->assertSame(2, $data['composer']['updates']);
        $this->assertSame(['start' => 3, 'end' => 3], $data['composer']['packages']);
        $this->assertSame([['package' => 'laravel/pulse', 'dev' => false, 'date' => '2026-03-20']], $data['composer']['added']);
        $this->assertSame([['package' => 'laravel/ui', 'dev' => false, 'date' => '2026-03-20']], $data['composer']['removed']);
        // symfony/console is not a direct dependency, so its major is not a headline.
        $this->assertSame([
            ['package' => 'laravel/framework', 'from' => '12.53.0', 'to' => '13.0.0', 'date' => '2026-03-20'],
        ], $data['composer']['majorUpgrades']);

        $this->assertSame([
            ['package' => 'tailwindcss', 'from' => '3.4.17', 'to' => '4.0.0', 'date' => '2026-04-02'],
        ], $data['npm']['majorUpgrades']);
        $this->assertSame(1, $data['npm']['updates']);
        $this->assertSame([], $result->notes);
    }

    public function test_a_reverted_and_repeated_upgrade_is_listed_once(): void
    {
        // Pixelfed, 2026: brick/math 0.14 -> 1.0, back, and again ten days later.
        $repository = $this->repository();
        $repository->write('composer.json', Locks::composerJson(['laravel/framework' => '^12.0', 'brick/math' => '*']));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v12.53.0', 'brick/math' => '0.14.8']));
        $repository->commit('Start', '2025-12-05T10:00:00+01:00');

        foreach ([['v13.0.0', '1.0.0', '2026-10-06'], ['v12.53.0', '0.14.8', '2026-10-07'], ['v13.0.0', '1.0.0', '2026-10-16']] as [$laravel, $math, $date]) {
            $repository->write('composer.lock', Locks::composer(['laravel/framework' => $laravel, 'brick/math' => $math]));
            $repository->commit('Lock '.$date, $date.'T10:00:00+02:00');
        }

        $data = $this->section($repository)->data;

        $this->assertSame([
            ['package' => 'brick/math', 'from' => '0.14.8', 'to' => '1.0.0', 'date' => '2026-10-06'],
            ['package' => 'laravel/framework', 'from' => '12.53.0', 'to' => '13.0.0', 'date' => '2026-10-06'],
        ], $data['composer']['majorUpgrades']);
        $this->assertSame([['from' => 12, 'to' => 13, 'fromVersion' => '12.53.0', 'toVersion' => '13.0.0', 'date' => '2026-10-06']], $data['laravel']['majorUpgrades']);
    }

    public function test_the_date_is_when_the_change_reached_the_main_line(): void
    {
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v12.53.0']));
        $repository->commit('Start', '2025-12-05T10:00:00+01:00');
        $repository->branch('upgrade');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.0.0']));
        $repository->commit('Upgrade on a branch', '2026-02-01T10:00:00+01:00');
        $repository->checkout('main');
        $repository->write('README.md', "main work\n");
        $repository->commit('Main work', '2026-02-15T10:00:00+01:00');
        $repository->merge('upgrade', '2026-03-10T10:00:00+01:00');

        $data = $this->section($repository)->data;

        $this->assertSame('2026-03-10', $data['laravel']['majorUpgrades'][0]['date']);
        $this->assertSame(1, $data['composer']['updates']);
    }

    public function test_missing_lock_files_give_notes(): void
    {
        $repository = $this->repository();
        $repository->write('composer.json', Locks::composerJson(['laravel/framework' => '^13.0']));
        $repository->write('package.json', Locks::packageJson(['vite' => '^7.0']));
        $repository->write('yarn.lock', "# yarn lockfile v1\n");
        $repository->commit('No locks', '2026-02-01T10:00:00+01:00');

        $result = $this->section($repository);

        $this->assertNull($result->data['laravel']);
        $this->assertFalse($result->data['composer']['lockFound']);
        $this->assertSame(['no-composer-lock', 'no-npm-lock'], array_column($result->notes, 'code'));
        $this->assertStringContainsString('yarn.lock', $result->notes[1]['message']);
    }

    public function test_past_year_ignores_later_changes(): void
    {
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v11.30.0']));
        $repository->commit('2025 start', '2025-01-10T10:00:00+01:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v12.0.0']));
        $repository->commit('Laravel 12', '2025-06-10T10:00:00+02:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.0.0']));
        $repository->commit('Laravel 13', '2026-03-20T10:00:00+01:00');

        $data = $this->section($repository, '2025')->data;

        $this->assertSame('12.0.0', $data['laravel']['end']);
        $this->assertSame(12, $data['laravel']['majorUpgrades'][0]['to']);
        $this->assertCount(1, $data['laravel']['majorUpgrades']);
    }

    public function test_app_in_a_monorepo_reads_its_own_lock(): void
    {
        $repository = $this->repository();
        $repository->write('apps/api/composer.lock', Locks::composer(['laravel/framework' => 'v12.53.0']));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v10.48.0']));
        $repository->commit('Start', '2025-12-01T10:00:00+01:00');
        $repository->write('apps/api/composer.lock', Locks::composer(['laravel/framework' => 'v13.0.0']));
        $repository->commit('API on Laravel 13', '2026-03-20T10:00:00+01:00');

        $data = $this->section($repository, null, 'apps/api')->data;

        $this->assertSame('12.53.0', $data['laravel']['start']);
        $this->assertSame('13.0.0', $data['laravel']['end']);
    }

    private function section(GitRepoBuilder $repository, ?string $year = null, string $folder = ''): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $directory = $folder === '' ? $repository->root() : $repository->path($folder);
        $info = (new RepositoryInspector($git))->inspect($directory, new Notes);
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve($year);
        $section = $this->app->make(DependenciesSection::class);
        $this->assertInstanceOf(LockHistory::class, $this->app->make(LockHistory::class));

        return $section->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', [])));
    }
}
