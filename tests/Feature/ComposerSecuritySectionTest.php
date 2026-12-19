<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\Period;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\ComposerSecuritySection;
use Jtargosz\Wrapped\Sections\SupportSection;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\TestCase;

final class ComposerSecuritySectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_laravel_13_45_has_six_open_advisories_and_a_resolution(): void
    {
        $this->fakePackagist();
        $repository = $this->repository();
        $repository->write('composer.json', Locks::composerJson(['laravel/framework' => '^13.0']));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->commit('Start', '2026-11-20T10:00:00+01:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.45.0']));
        $repository->commit('Pin 13.45', '2026-12-01T10:00:00+01:00');

        $result = $this->section($repository);
        $summary = $result->data['summary'];

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertSame(6, $summary['open']);
        $this->assertSame(['medium' => 6], $summary['severity']['open']);

        $story = $this->story($repository, $result);
        $open = $story->slide('security-open');
        $resolutions = $story->slide('resolutions');

        $this->assertNotNull($open);
        $this->assertFalse($open->isPublic());
        $this->assertSame('6 known vulnerabilities are still in the lock files.', $open->lines[0]);
        $this->assertNotNull($resolutions);
        $this->assertSame([
            'Update laravel/framework to 13.46.0 or later: composer update laravel/framework --with-dependencies',
            'Then check with: composer audit',
        ], $resolutions->lines);
        $this->assertNull($story->slide('security-patched'));

        // The public story says nothing about them.
        $public = $this->story($repository, $result, true);
        $this->assertNull($public->slide('security-open'));
        $this->assertNull($public->slide('resolutions'));
    }

    public function test_updating_to_13_46_turns_them_into_patched(): void
    {
        $this->fakePackagist();
        $repository = $this->repository();
        $repository->write('composer.json', Locks::composerJson(['laravel/framework' => '^13.0']));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.45.0']));
        $repository->commit('Start', '2026-11-20T10:00:00+01:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->commit('Laravel 13.46', '2026-12-11T10:00:00+01:00');

        $result = $this->section($repository);
        $summary = $result->data['summary'];

        $this->assertSame(0, $summary['open']);
        $this->assertSame(6, $summary['patched']);
        $this->assertSame(2, $summary['medianDaysToPatch']);

        $slide = $this->story($repository, $result, true)->slide('security-patched');

        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame('6', $slide->headline);
        $this->assertSame('6 known vulnerabilities in Composer packages were patched by updates.', $slide->lines[0]);
        $this->assertSame('Median time to patch: 2 days after publication.', $slide->lines[1]);
        $this->assertStringNotContainsString('laravel/framework', implode(' ', $slide->lines));
    }

    public function test_versions_replaced_before_publication_were_ahead_of_the_advisory(): void
    {
        $this->fakePackagist();
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.44.0']));
        $repository->commit('Start', '2026-11-20T10:00:00+01:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->commit('Update', '2026-11-25T10:00:00+01:00');

        $data = $this->section($repository)->data;
        $summary = $data['summary'];

        // 13.44.0 was hit by the advisories of 2 and 9 December; it was gone on 25 November.
        $this->assertSame(0, $summary['open']);
        $this->assertGreaterThanOrEqual(6, $summary['patchedBefore']);

        foreach ($data['exposures'] as $exposure) {
            if ($exposure['advisory']['published'] >= '2026-12-01') {
                $this->assertSame(ExposureCalculator::PATCHED_BEFORE, $exposure['status'], $exposure['advisory']['id']);
            }
        }
    }

    public function test_composer_settings_that_widen_trust(): void
    {
        $this->fakePackagist();
        $repository = $this->repository();
        $repository->write('composer.json', (string) json_encode(['require' => ['acme/a' => '^1.0'], 'config' => ['allow-plugins' => ['pestphp/pest-plugin' => true]]]));
        $repository->write('composer.lock', Locks::composer(['acme/a' => 'v1.0.0']));
        $repository->commit('Start', '2025-10-10T10:00:00+02:00');

        $lock = json_decode(Locks::composer(['acme/a' => 'v1.0.0', 'acme/fork' => 'dev-main']), true);
        $lock['packages'][1]['dist'] = null;
        $repository->write('composer.lock', (string) json_encode($lock));
        $repository->write('composer.json', (string) json_encode([
            'require' => ['acme/a' => '^1.0', 'acme/fork' => 'dev-main'],
            'minimum-stability' => 'dev',
            // php-http/discovery comes with laravel/laravel, so it is not a signal.
            'config' => ['allow-plugins' => ['pestphp/pest-plugin' => true, 'php-http/discovery' => true, 'acme/installer' => true], 'secure-http' => false],
        ]));
        $repository->commit('Fork', '2026-05-04T10:00:00+02:00');

        $result = $this->section($repository);
        $types = array_column($result->data['signals'], 'type');

        $this->assertSame(['plugin', 'minimum-stability', 'secure-http', 'vcs-source'], $types);
        $this->assertSame(['type' => 'plugin', 'plugin' => 'acme/installer', 'date' => '2026-05-04'], $result->data['signals'][0]);
        $this->assertSame('acme/fork', $result->data['signals'][3]['package']);
        $this->assertStringContainsString('1 locked version is a branch', $result->notes[0]['message']);

        $slide = $this->story($repository, $result)->slide('supply-chain-review');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertSame('The Composer plugin acme/installer was allowed on 4 May 2026.', $slide->lines[0]);
    }

    public function test_packages_outside_packagist_and_offline_runs_are_noted(): void
    {
        $this->fakePackagist(['acme/private']);
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['acme/private' => 'v1.0.0', 'laravel/framework' => 'v13.46.0']));
        $repository->commit('Start', '2026-03-01T10:00:00+01:00');

        $result = $this->section($repository);
        $this->assertSame('packagist-unknown', $result->notes[0]['code']);
        $this->assertStringContainsString('acme/private', $result->notes[0]['message']);

        $other = $this->repository();
        $other->write('composer.lock', Locks::composer(['acme/new' => 'v1.0.0']));
        $other->commit('Start', '2026-03-01T10:00:00+01:00');
        $offline = $this->section($other, true);

        $this->assertSame(SectionStatus::Partial, $offline->status);
        $this->assertFalse($offline->data['checked']);
        $this->assertSame('packagist-unchecked', $offline->notes[0]['code']);
    }

    public function test_without_composer_lock_nothing_is_claimed(): void
    {
        $this->fakePackagist();
        $repository = $this->repository();
        $repository->write('README.md', "# Shop\n");
        $repository->commit('Start', '2026-03-01T10:00:00+01:00');

        $result = $this->section($repository);

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertFalse($result->data['lockFound']);
        $this->assertSame([], $result->notes);
    }

    public function test_exposure_end_is_the_main_line_date(): void
    {
        $this->fakePackagist();
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.45.0']));
        $repository->commit('Start', '2026-11-20T10:00:00+01:00');
        $repository->branch('update');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->commit('Update on a branch', '2026-12-09T10:00:00+01:00');
        $repository->checkout('main');
        $repository->merge('update', '2026-12-12T10:00:00+01:00');

        $exposures = $this->section($repository)->data['exposures'];
        $december = array_filter($exposures, static fn (array $exposure): bool => $exposure['advisory']['published'] === '2026-12-09');

        foreach ($december as $exposure) {
            $this->assertSame(ExposureCalculator::PATCHED, $exposure['status']);
            $this->assertSame('2026-12-12', $exposure['end']);
            $this->assertSame(3, $exposure['daysToPatch']);
        }
    }

    private function section(GitRepoBuilder $repository, bool $offline = false): SectionResult
    {
        [$period, $info, $clock] = $this->context($repository);

        return $this->app->make(ComposerSecuritySection::class)->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', []), $offline));
    }

    private function story(GitRepoBuilder $repository, SectionResult $security, bool $public = false): Story
    {
        [$period, $info, $clock] = $this->context($repository);
        // As with --path: the PHP running the tests says nothing about this repository.
        $support = $this->app->make(SupportSection::class)->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', []), external: true));
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Shop', 'period' => $period->toArray()]))->withSection($security)->withSection($support);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }

    /**
     * @return array{0: Period, 1: RepositoryInfo, 2: FixedClock}
     */
    private function context(GitRepoBuilder $repository): array
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $clock = FixedClock::at('2026-12-15 10:00:00');

        return [(new PeriodResolver($clock))->resolve(null), (new RepositoryInspector($git))->inspect($repository->root(), new Notes), $clock];
    }
}
