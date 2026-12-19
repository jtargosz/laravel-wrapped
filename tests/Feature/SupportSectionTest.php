<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\SupportSection;
use Jtargosz\Wrapped\Security\SupportPolicy;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\TestCase;

final class SupportSectionTest extends TestCase
{
    public function test_days_on_laravel_10_after_its_security_fixes_ended(): void
    {
        $repository = $this->repository();
        $repository->write('composer.json', $this->composerJson('8.2.0'));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v10.48.29']));
        $repository->commit('Old app', '2024-11-03T10:00:00+01:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v11.45.0']));
        $repository->commit('Laravel 11', '2025-03-01T10:00:00+01:00');

        $data = $this->section($repository, '2025', '2025-12-31')->data;

        // 5 February (the day after 4 February) to 1 March.
        $this->assertSame(['10' => 24], $data['laravel']['unsupported']);
        $this->assertSame(24, $data['laravel']['unsupportedDays']);
        $this->assertTrue($data['laravel']['supported']);
        $this->assertSame('2026-03-12', $data['laravel']['securityUntil']);
        $this->assertSame(['version' => '8.2', 'source' => 'platform'], array_intersect_key($data['php'], ['version' => 1, 'source' => 1]));
        $this->assertTrue($data['php']['supported']);
        $this->assertSame(['subject' => 'laravel', 'version' => '11', 'date' => '2026-03-12', 'days' => 71], $data['next']);

        $slide = $this->story($repository, $data, '2025')->slide('security-support');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertContains('24 days on Laravel 10 without security fixes.', $slide->lines);
    }

    public function test_supported_all_period_is_public_good_news(): void
    {
        $repository = $this->repository();
        $repository->write('composer.json', $this->composerJson('8.4'));
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v12.40.0']));
        $repository->commit('App', '2025-11-03T10:00:00+01:00');
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->commit('Laravel 13', '2026-03-20T10:00:00+01:00');

        $data = $this->section($repository)->data;
        $story = $this->story($repository, $data, null, true);
        $slide = $story->slide('security-support');

        $this->assertSame(0, $data['laravel']['unsupportedDays']);
        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame('458 days', $slide->headline);
        $this->assertSame([
            'Security fixes for Laravel 13 end in 458 days, on 17 Mar 2028.',
            'PHP 8.4 gets security fixes until 31 Dec 2028.',
            'On a supported Laravel all period.',
        ], $slide->lines);
        $this->assertContains('always-supported', array_column($this->app->make(StoryBuilder::class)->build(
            (new Snapshot('t', 't', ['project' => 'Shop']))
                ->withSection(SectionResult::ok('activity', ['commits' => 1]))
                ->withSection(SectionResult::ok('support', $data)),
            true, new Hide, '2026-12-15'
        )->badges, 'id'));
    }

    public function test_php_from_the_runtime_is_said_so_and_left_out_for_another_folder(): void
    {
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->commit('App', '2026-03-20T10:00:00+01:00');

        $runtime = $this->section($repository)->data['php'];
        $this->assertSame('runtime', $runtime['source']);
        $this->assertSame(PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION, $runtime['version']);
        $this->assertNull($runtime['unsupportedDays']);

        $this->assertNull($this->section($repository, null, null, true)->data['php']);
    }

    public function test_versions_newer_than_the_policy_are_not_called_unsupported(): void
    {
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v14.2.0']));
        $repository->commit('Future', '2027-04-01T10:00:00+01:00');

        $result = $this->section($repository, '2027', '2027-12-15', true);

        $this->assertSame('unknown', $result->data['laravel']['status']);
        $this->assertTrue($result->data['laravel']['supported']);
        $this->assertSame('support-policy-outdated', $result->notes[0]['code']);
    }

    public function test_policy_lookups(): void
    {
        $policy = SupportPolicy::fromFile();

        $this->assertSame('2025-02-04', $policy->laravel(10)['security']);
        $this->assertSame(SupportPolicy::ENDED, $policy->laravel(5)['status']);
        $this->assertSame(SupportPolicy::UNKNOWN, $policy->laravel(14)['status']);
        $this->assertSame('2025-12-31', $policy->php('8.1')['security']);
        $this->assertSame(SupportPolicy::ENDED, $policy->php('7.1')['status']);
        $this->assertSame('8.2', SupportPolicy::phpBranch('^8.2.1'));
        $this->assertNull(SupportPolicy::phpBranch('8'));
        $this->assertTrue(SupportPolicy::supportedOn($policy->php('8.1'), '2025-12-31'));
        $this->assertFalse(SupportPolicy::supportedOn($policy->php('8.1'), '2026-01-01'));
    }

    private function composerJson(string $platform): string
    {
        return (string) json_encode(['require' => ['php' => '^8.2', 'laravel/framework' => '*'], 'config' => ['platform' => ['php' => $platform]]]);
    }

    private function section(GitRepoBuilder $repository, ?string $year = null, ?string $today = null, bool $external = false): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $clock = FixedClock::at(($today ?? '2026-12-15').' 10:00:00');
        $period = (new PeriodResolver($clock))->resolve($year);
        $info = (new RepositoryInspector($git))->inspect($repository->root(), new Notes);

        return $this->app->make(SupportSection::class)->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', []), external: $external));
    }

    /**
     * @param  array<string, mixed>  $support
     */
    private function story(GitRepoBuilder $repository, array $support, ?string $year = null, bool $public = false): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Shop']))->withSection(SectionResult::ok('support', $support));

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }
}
