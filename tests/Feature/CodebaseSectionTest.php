<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\CodebaseSection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CodebaseSectionTest extends TestCase
{
    public function test_new_files_by_type_tests_and_todos(): void
    {
        $repository = $this->repository();
        // Every file has its own content, so rename detection pairs only the real move.
        $repository->write('app/Models/User.php', "<?php\n// TODO: add a profile\n");
        $repository->write('app/Http/Controllers/OldController.php', "<?php\n// old\n");
        $repository->write('app/Http/Controllers/HomeController.php', "<?php\n// home\n");
        $repository->write('tests/Feature/HomeTest.php', "<?php\nclass HomeTest {\n    public function test_home() {}\n    public function test_about() {}\n}\n");
        $repository->commit('Last year', '2025-06-01T10:00:00+02:00');

        $repository->write('database/migrations/2026_01_10_000000_create_orders_table.php', "<?php\n// orders\n");
        $repository->write('database/migrations/2026_02_10_000000_create_invoices_table.php', "<?php\n// invoices\n");
        $repository->write('app/Models/Order.php', "<?php\n// FIXME: rounding\n");
        $repository->write('app/Livewire/Checkout.php', "<?php\n// checkout\n");
        $repository->write('app/Filament/Resources/OrderResource.php', "<?php\n// resource\n");
        $repository->delete('app/Http/Controllers/OldController.php');
        // A move is neither new nor removed.
        $repository->move('app/Http/Controllers/HomeController.php', 'app/Http/Controllers/Site/HomeController.php');
        $repository->write('tests/Feature/OrderTest.php', "<?php\n\nit('creates orders', function () {});\ntest('totals', function () {});\n");
        $repository->write('tests/Unit/MathTest.php', "<?php\nclass MathTest {\n    #[Test]\n    public function adds() {}\n    /** @test */\n    public function subtracts() {}\n}\n");
        $repository->write('composer.lock', "{}\n");
        $repository->commit('The 2026 work', '2026-03-10T10:00:00+01:00');

        $repository->write('app/Models/User.php', "<?php\n// profile done\n");
        $repository->commit('Profile', '2026-04-10T10:00:00+02:00');

        $result = $this->section($repository);
        $data = $result->data;

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertEquals([
            'migrations' => 2,
            'models' => 1,
            'livewire' => 1,
            'filament' => 1,
            'tests' => 2,
        ], $data['built']);
        $this->assertSame(['controllers' => 1], $data['removed']);
        // composer.lock is generated and not counted.
        $this->assertSame(['start' => 4, 'end' => 10, 'added' => 7, 'removed' => 1], $data['files']);
        $this->assertSame(['start' => 2, 'end' => 6, 'files' => ['start' => 1, 'end' => 3]], $data['tests']);
        $this->assertSame(1, $data['todos']['start']);
        $this->assertSame(1, $data['todos']['end']);
        $this->assertSame([
            'date' => '2026-03-10',
            'file' => 'app/Models/Order.php',
            'line' => 2,
            'text' => '// FIXME: rounding',
            'author' => GitRepoBuilder::AUTHOR,
        ], $data['todos']['oldest']);
    }

    #[DataProvider('skeletons')]
    public function test_skeleton_structure_is_recognized(string $start, string $end): void
    {
        $repository = $this->repository();
        $this->writeSkeleton($repository, $start);
        $repository->commit('Skeleton', '2025-10-01T10:00:00+02:00');
        $this->writeSkeleton($repository, $end);
        $repository->commit('Upgrade', '2026-03-20T10:00:00+01:00');

        $data = $this->section($repository)->data;

        $this->assertSame(['start' => $start, 'end' => $end], $data['skeleton']);
        $this->assertSame($start !== $end ? 1 : 0, $data['removed']['middleware'] ?? 0);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function skeletons(): array
    {
        return [
            'still Laravel 10 style' => ['laravel-10', 'laravel-10'],
            'moved to the slim skeleton' => ['laravel-10', 'laravel-11'],
            'Laravel 11 and later' => ['laravel-11', 'laravel-11'],
        ];
    }

    public function test_history_that_starts_inside_the_period_counts_everything_as_new(): void
    {
        $repository = $this->repository();
        $repository->write('app/Models/User.php', "<?php\n");
        $repository->commit('First commit', '2026-02-01T10:00:00+01:00');

        $data = $this->section($repository)->data;

        $this->assertSame(['models' => 1], $data['built']);
        $this->assertNull($data['startCommit']);
        $this->assertSame(0, $data['tests']['start']);
    }

    public function test_app_in_a_monorepo_counts_only_its_folder(): void
    {
        $repository = $this->repository();
        $repository->write('apps/api/app/Models/User.php', "<?php\n");
        $repository->commit('Start', '2025-12-01T10:00:00+01:00');
        $repository->write('apps/api/app/Models/Order.php', "<?php\n// TODO: currency\n");
        $repository->write('apps/web/app/Models/Page.php', "<?php\n// TODO: other app\n");
        $repository->write('apps/api/tests/Unit/OrderTest.php', "<?php\ntest('totals', fn () => true);\n");
        $repository->commit('Work', '2026-03-01T10:00:00+01:00');

        $data = $this->section($repository, 'apps/api')->data;

        $this->assertSame(['models' => 1, 'tests' => 1], $data['built']);
        $this->assertSame(1, $data['tests']['end']);
        $this->assertSame(1, $data['todos']['end']);
        $this->assertSame('app/Models/Order.php', $data['todos']['oldest']['file']);
    }

    private function writeSkeleton(GitRepoBuilder $repository, string $skeleton): void
    {
        if ($skeleton === 'laravel-10') {
            $repository->write('app/Http/Kernel.php', "<?php\nclass Kernel {}\n");
            $repository->write('app/Http/Middleware/Authenticate.php', "<?php\n");
            $repository->write('bootstrap/app.php', "<?php\n\$app = new Illuminate\\Foundation\\Application(\n    \$_ENV['APP_BASE_PATH'] ?? dirname(__DIR__)\n);\n");

            return;
        }

        $repository->delete('app/Http/Kernel.php');
        $repository->delete('app/Http/Middleware/Authenticate.php');
        $repository->write('bootstrap/app.php', "<?php\n\nreturn Application::configure(basePath: dirname(__DIR__))\n    ->withRouting(web: __DIR__.'/../routes/web.php')\n    ->create();\n");
    }

    private function section(GitRepoBuilder $repository, string $folder = ''): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $directory = $folder === '' ? $repository->root() : $repository->path($folder);
        $info = (new RepositoryInspector($git))->inspect($directory, new Notes);
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve();

        return $this->app->make(CodebaseSection::class)->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', [])));
    }
}
