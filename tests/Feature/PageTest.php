<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Gate;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\TestCase;
use Laravel\Boost\Middleware\InjectBoost;

final class PageTest extends TestCase
{
    private GitRepoBuilder $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
        $this->repo = $this->repository();
        $this->repo->write('app/Models/Order.php', "<?php\n");
        $this->repo->commit('Add orders', '2026-03-20T22:15:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($this->repo->root())));
        $this->app['config']->set('wrapped.repository', $this->repo->root());
    }

    public function test_page_is_closed_outside_local_with_instructions(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');

        $response = $this->get('/wrapped');

        $response->assertStatus(403);
        $response->assertSee("Gate::define('viewWrapped'", false);
        $response->assertSee('php artisan wrapped');
    }

    public function test_build_step_is_closed_when_the_gate_says_no(): void
    {
        Gate::define('viewWrapped', static fn ($user = null): bool => false);

        $this->postJson('/wrapped/build/activity')->assertStatus(403);
    }

    public function test_default_gate_opens_in_local(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'local');

        $this->get('/wrapped')->assertOk();
    }

    public function test_own_gate_wins_over_the_default(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        Gate::define('viewWrapped', static fn ($user = null): bool => true);

        $this->get('/wrapped')->assertOk();
    }

    public function test_without_a_snapshot_the_page_builds_one_section_per_request(): void
    {
        $this->openLocally();

        $page = $this->get('/wrapped');

        $page->assertOk();
        $page->assertSee('Building your Wrapped');
        $page->assertSee('data-build', false);
        $this->assertStringContainsString('\/wrapped\/build\/xsection', (string) $page->getContent());

        foreach (['activity', 'codebase', 'dependencies', 'composer-security', 'npm-security', 'support', 'secrets', 'code-security', 'crypto', 'sensitive-data', 'db-encryption'] as $section) {
            $this->postJson('/wrapped/build/'.$section)
                ->assertOk()
                ->assertJson(['section' => $section, 'status' => 'ok', 'hint' => null]);
        }

        $story = $this->get('/wrapped');
        $story->assertOk();
        $story->assertSee('data-player', false);
        $story->assertSee('1 commit on 1 day.');
        // The build screen stays in the page, hidden, for "Rebuild".
        $story->assertSee('"building":false', false);
        $this->assertMatchesRegularExpression('/data-build\s+hidden/', (string) $story->getContent());
    }

    public function test_unknown_section_is_not_found(): void
    {
        $this->openLocally();

        $this->postJson('/wrapped/build/secrets-of-others')->assertNotFound();
    }

    public function test_build_route_is_in_the_web_group_with_csrf(): void
    {
        $route = app('router')->getRoutes()->getByName('wrapped.build');

        $this->assertNotNull($route);
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertSame(['POST'], $route->methods());
    }

    public function test_page_has_a_strict_content_security_policy_and_no_inline_code(): void
    {
        $this->openLocally();
        $this->buildEverything();

        $response = $this->get('/wrapped');
        $html = (string) $response->getContent();

        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("style-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertDoesNotMatchRegularExpression('/\sstyle="/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+="/i', $html);

        preg_match_all('/<script\b([^>]*)>/i', $html, $scripts);

        foreach ($scripts[1] as $attributes) {
            $this->assertTrue(
                str_contains($attributes, 'src=') || str_contains($attributes, 'type="application/json"'),
                'Only external scripts and JSON data blocks: '.$attributes
            );
        }
    }

    public function test_text_from_the_repository_is_escaped(): void
    {
        $this->repo->write('app/Models/Invoice.php', "<?php\n".str_repeat("// line\n", 120));
        $this->repo->commit('<img src=x onerror=alert(1)> big change', '2026-03-21T10:00:00+01:00', '<script>alert(1)</script>', 'evil@example.com');
        $this->openLocally();
        $this->buildEverything();

        $html = (string) $this->get('/wrapped')->getContent();

        // git itself drops < and > from author names; the subject keeps them.
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function test_new_commits_show_the_rebuild_banner(): void
    {
        $this->openLocally();
        $this->buildEverything();
        $this->repo->write('app/Models/Order.php', "<?php\n// new\n");
        $this->repo->commit('Later work', '2026-03-22T10:00:00+01:00');

        $page = $this->get('/wrapped');

        $page->assertOk();
        $page->assertSee('There are new commits since this Wrapped was built.');
        $page->assertSee('data-action="rebuild"', false);
    }

    public function test_hide_flags_reach_the_story(): void
    {
        $this->openLocally();
        $this->buildEverything();

        $page = $this->get('/wrapped?hide=name');

        $page->assertOk();
        $page->assertSee('Our Laravel app');
        $page->assertDontSee(basename($this->repo->root()).' · 2026 so far Wrapped');
        $this->get('/wrapped?hide=emails')->assertStatus(422);
    }

    public function test_assets_are_served_from_a_fixed_list(): void
    {
        $js = $this->get('/wrapped/assets/wrapped.js');
        $js->assertOk();
        $this->assertStringStartsWith('text/javascript', (string) $js->headers->get('Content-Type'));
        $this->assertSame('nosniff', $js->headers->get('X-Content-Type-Options'));

        $this->get('/wrapped/assets/wrapped.css')->assertOk();
        $this->get('/wrapped/assets/other.js')->assertNotFound();
        $this->get('/wrapped/assets/..%2F..%2Fcomposer.json')->assertNotFound();
        $this->get('/wrapped/assets/../../composer.json')->assertNotFound();
    }

    public function test_scripts_injected_by_laravel_boost_are_kept_off_the_page(): void
    {
        if (! class_exists(InjectBoost::class)) {
            require_once __DIR__.'/../Fixtures/Boost/InjectBoost.php';
        }

        // Through the HTTP kernel, which would otherwise overwrite the router's groups.
        $this->app->make(HttpKernel::class)->appendMiddlewareToGroup('web', InjectBoost::class);
        $this->app['router']->middleware('web')->get('/other-page', static fn (): string => '<html><head><title>x</title></head><body>x</body></html>');
        $this->openLocally();

        $this->assertStringContainsString('browser-logger-active', (string) $this->get('/other-page')->getContent());
        $this->assertStringNotContainsString('browser-logger-active', (string) $this->get('/wrapped')->getContent());
    }

    public function test_debugbar_is_turned_off_for_the_page(): void
    {
        $debugbar = new class
        {
            public bool $enabled = true;

            public function disable(): void
            {
                $this->enabled = false;
            }
        };
        $this->app->instance('debugbar', $debugbar);
        $this->openLocally();

        $this->get('/wrapped')->assertOk();

        $this->assertFalse($debugbar->enabled);
    }

    public function test_badges_are_listed_once(): void
    {
        $slide = new Slide('badges', 'badges', Slide::PUBLIC, 'Badges', ['Test Guardian: 72 new tests.'], [
            'badges' => [['id' => 'test-guardian', 'name' => 'Test Guardian', 'text' => '72 new tests.', 'value' => 72]],
        ]);

        $html = view('wrapped::slide', ['slide' => $slide])->render();

        $this->assertSame(1, substr_count($html, '72 new tests.'));
    }

    public function test_partial_build_step_returns_a_hint(): void
    {
        $this->openLocally();
        $this->app['config']->set('wrapped.page.step_seconds', 0);

        $response = $this->postJson('/wrapped/build/codebase');

        $response->assertOk();
        $this->assertContains($response->json('status'), ['ok', 'partial']);
        $this->assertNotNull($this->app->make(SnapshotStore::class)->load('2026')?->section('codebase'));
    }

    /**
     * Opens the page with a gate rather than the "local" environment: the
     * environment must stay "testing", where Laravel skips CSRF checks.
     */
    private function openLocally(): void
    {
        Gate::define('viewWrapped', static fn ($user = null): bool => true);
    }

    private function buildEverything(): void
    {
        foreach (['activity', 'codebase', 'dependencies', 'composer-security', 'npm-security', 'support', 'secrets', 'code-security', 'crypto', 'sensitive-data', 'db-encryption'] as $section) {
            $this->postJson('/wrapped/build/'.$section)->assertOk();
        }
    }
}
