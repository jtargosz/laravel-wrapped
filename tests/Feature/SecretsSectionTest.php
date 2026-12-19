<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Support\Facades\Gate;
use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\SecretsSection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\FakeSecrets;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\TestCase;

final class SecretsSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_env_added_in_march_and_removed_in_april(): void
    {
        $stripe = FakeSecrets::all()['stripe-live-key'];
        $repository = $this->repository();
        $repository->write('README.md', "# Shop\n");
        $repository->commit('Start', '2026-01-05T10:00:00+01:00');
        $repository->write('.env', "APP_NAME=Shop\nAPP_KEY=".FakeSecrets::appKey()."\nSTRIPE_SECRET=".$stripe."\n");
        $added = $repository->commit('Add env', '2026-03-12T10:00:00+01:00', 'Ada');
        $repository->delete('.env');
        $repository->commit('Remove env', '2026-04-02T10:00:00+02:00');

        $result = $this->section($repository);
        $findings = $this->byRule($result->data['findings']);

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertSame(['env-file', 'laravel-app-key', 'stripe-live-key'], array_keys($findings));
        $this->assertSame(3, $result->data['commits']);

        foreach ($findings as $finding) {
            $this->assertSame($added, $finding['commit']);
            $this->assertSame('2026-03-12', $finding['date']);
            $this->assertSame('Ada', $finding['author']);
            $this->assertSame('.env', $finding['file']);
            $this->assertFalse($finding['inHead']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $finding['fingerprint']);
        }

        $this->assertSame(3, $findings['stripe-live-key']['line']);
        $this->assertSame(['found' => 3, 'inHead' => 0, 'historyOnly' => 3], $result->data['summary']);

        $slide = $this->story($result)->slide('secrets-found');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertSame('3 secrets or sensitive files were committed; 0 still in HEAD.', $slide->lines[0]);
        $this->assertStringStartsWith('Stripe live key in .env:3, committed 12 Mar 2026 ('.substr($added, 0, 7).'), removed since, still in the history · ', $this->line($slide->lines, 'Stripe'));

        $resolutions = $this->story($result)->slide('resolutions');
        $this->assertNotNull($resolutions);
        $this->assertStringStartsWith('Revoke and replace these keys at the provider: Laravel APP_KEY, Stripe live key.', $resolutions->lines[0]);
        $this->assertStringContainsString('APP_PREVIOUS_KEYS', $resolutions->lines[1]);
        $this->assertStringContainsString('does not help', implode("\n", $resolutions->lines));
        $this->assertNull($this->story($result, true)->slide('secrets-clean'));
    }

    public function test_secret_still_in_head_is_shown_where_it_is_now(): void
    {
        $token = FakeSecrets::all()['github-pat'];
        $key = FakeSecrets::privateKey();
        $repository = $this->repository();
        $repository->write('config/old.php', "<?php\nreturn ['token' => '".$token."'];\n");
        $repository->write('deploy/server.pem', $key);
        $repository->commit('Old secrets', '2025-06-01T10:00:00+02:00');
        $repository->write('config/services.php', "<?php\n\nreturn [\n    'github' => '".$token."',\n];\n");
        $repository->write('docs/key.txt', "notes\n".$key);
        $repository->commit('Copy the token', '2026-05-04T10:00:00+02:00');

        $result = $this->section($repository);
        $findings = $result->data['findings'];
        $byFile = [];

        foreach ($findings as $finding) {
            $byFile[$finding['rule'].' '.$finding['file']] = $finding;
        }

        // Added before the period and still there: no commit of this period.
        $this->assertNull($byFile['pem-private-key deploy/server.pem']['commit']);
        // The same token as in config/old.php: one finding, first seen in May.
        $this->assertSame('2026-05-04', $byFile['github-pat config/services.php']['date']);
        $this->assertSame(4, $byFile['github-pat config/services.php']['line']);
        $this->assertTrue($byFile['github-pat config/services.php']['inHead']);
        // The private key's fingerprint is the same in the history and at HEAD.
        $this->assertTrue($byFile['private-key docs/key.txt']['inHead']);
        $this->assertCount(1, array_filter($findings, static fn (array $finding): bool => $finding['rule'] === 'github-pat'));
    }

    public function test_binary_large_excluded_and_ignored_files(): void
    {
        $token = FakeSecrets::all()['gitlab-pat'];
        $repository = $this->repository();
        $repository->write('public/logo.png', "\x89PNG\r\n\x1a\n\0\0".$token);
        $repository->write('storage/big.log', str_repeat("line\n", 220000).$token."\n");
        $repository->write('tests/fixtures/keys.php', "<?php\n'".$token."';\n");
        $repository->write('vendor/acme/sdk/test.php', "<?php\n'".FakeSecrets::all()['github-pat']."';\n");
        $repository->write('config/a.php', "<?php\n'".FakeSecrets::all()['npm-access-token']."';\n");
        $repository->commit('Files', '2025-06-01T10:00:00+02:00');

        $this->app['config']->set('wrapped.secrets.exclude', ['tests/fixtures/**']);
        $npm = $this->section($repository)->data['findings'];
        $this->assertSame(['npm-access-token'], array_column($npm, 'rule'));

        $this->app['config']->set('wrapped.secrets.ignore_fingerprints', [$npm[0]['fingerprint']]);
        $result = $this->section($repository);

        $this->assertSame([], $result->data['findings']);
        $this->assertSame(1, $result->data['ignored']);
        $this->assertSame('secrets-skipped-files', $result->notes[0]['code']);
        $this->assertStringContainsString('2 binary or larger than 1 MB files', $result->notes[0]['message']);
    }

    public function test_time_limit_makes_the_scan_partial_and_never_clean(): void
    {
        $repository = $this->repository();

        foreach (range(1, 30) as $i) {
            $repository->write('file'.$i.'.txt', str_repeat("text\n", 2000));
            $repository->commit('Commit '.$i, sprintf('2026-03-%02dT10:00:00+01:00', $i));
        }

        $this->app['config']->set('wrapped.secrets.max_seconds', 0.000001);
        $result = $this->section($repository);

        $this->assertSame(SectionStatus::Partial, $result->status);
        $this->assertFalse($result->data['complete']);
        $this->assertSame('secrets-partial', $result->notes[0]['code']);
        $this->assertNull($this->story($result, true)->slide('secrets-clean'));
    }

    public function test_clean_history_is_public_good_news(): void
    {
        $repository = $this->repository();
        $repository->write('.env.example', "APP_KEY=\nSTRIPE_SECRET=\n");
        $repository->write('config/services.php', "<?php\nreturn ['stripe' => env('STRIPE_SECRET')];\n");
        $repository->commit('Start', '2026-02-01T10:00:00+01:00');

        $result = $this->section($repository);
        $story = $this->story($result, true);
        $slide = $story->slide('secrets-clean');

        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame('0', $slide->headline);
        $this->assertSame('No API keys, private keys or .env files in 1 commit and 2 files at HEAD.', $slide->lines[0]);
        $this->assertContains('clean-history', array_column($this->app->make(StoryBuilder::class)->build(
            (new Snapshot('t', 't', ['project' => 'Shop']))->withSection(SectionResult::ok('activity', ['commits' => 1]))->withSection($result),
            true, new Hide, '2026-12-15'
        )->badges, 'id'));
    }

    public function test_no_value_reaches_any_output(): void
    {
        $values = [...array_values(FakeSecrets::all()), FakeSecrets::appKey(), explode("\n", FakeSecrets::privateKey())[1]];
        $repository = $this->repository();
        $repository->write('README.md', "# Shop\n");
        $repository->commit('Start', '2026-01-05T10:00:00+01:00');
        $lines = array_map(static fn (string $value): string => "    '".md5($value)."' => '".$value."',", $values);
        $repository->write('config/leaks.php', "<?php\nreturn [\n".implode("\n", $lines)."\n];\n");
        $repository->write('.env', 'APP_KEY='.FakeSecrets::appKey()."\n");
        $repository->write('id.pem', FakeSecrets::privateKey());
        $repository->commit('Leak everything', '2026-03-12T10:00:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));
        $this->app['config']->set('wrapped.repository', $repository->root());

        [$code, $console] = $this->wrapped();
        $this->assertSame(0, $code, $console);
        [, $json] = $this->wrapped(['--format' => 'json']);
        [, $public] = $this->wrapped(['--format' => 'json', '--public' => true]);
        [, $agent] = $this->wrapped(['--format' => 'agent']);
        [, $markdown] = $this->wrapped(['--format' => 'markdown']);
        $snapshot = (string) file_get_contents($this->app->make(SnapshotStore::class)->path('2026'));
        Gate::define('viewWrapped', static fn ($user = null): bool => true);
        $html = (string) $this->get('/wrapped')->getContent();

        $this->assertStringContainsString('Secrets found', $console);
        $this->assertStringContainsString('Secrets found', $html);
        $this->assertGreaterThanOrEqual(22, substr_count($snapshot, '"fingerprint"'));

        $story = $this->app->make(StoryBuilder::class)->build(Snapshot::fromArray((array) json_decode($snapshot, true)) ?? new Snapshot('t', 't', []), true, new Hide, '2026-12-15');
        $cards = '';

        foreach ($story->slides as $slide) {
            $cards .= $this->app->make(CardRenderer::class)->render($story, $slide, CardFormat::Og);
        }

        // The agent report names every finding by its fingerprint, never by the value.
        $this->assertStringContainsString('Move the Stripe live key out of config/leaks.php', $agent);
        $this->assertStringContainsString('Stop tracking .env', $agent);

        foreach (['console' => $console, 'json' => $json, 'public json' => $public, 'agent' => $agent, 'markdown' => $markdown, 'snapshot' => $snapshot, 'html' => $html, 'cards' => $cards] as $output => $text) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, $text, $output);
                // Nor a long enough piece of it to be useful.
                $this->assertStringNotContainsString(substr($value, -16), $text, $output);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return array<string, array<string, mixed>>
     */
    private function byRule(array $findings): array
    {
        $byRule = [];

        foreach ($findings as $finding) {
            $byRule[$finding['rule']] = $finding;
        }

        ksort($byRule);

        return $byRule;
    }

    /**
     * @param  list<string>  $lines
     */
    private function line(array $lines, string $start): string
    {
        foreach ($lines as $line) {
            if (str_starts_with($line, $start)) {
                return $line;
            }
        }

        return '';
    }

    private function section(GitRepoBuilder $repository): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve(null);
        $info = (new RepositoryInspector($git))->inspect($repository->root(), new Notes);

        return $this->app->make(SecretsSection::class)->run(new SectionContext(
            $period, $info, $clock, new Snapshot('test', 'test', []),
            config: (array) $this->app['config']->get('wrapped'),
        ));
    }

    private function story(SectionResult $secrets, bool $public = false): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Shop', 'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'key' => '2026', 'label' => '2026 so far']]))->withSection($secrets);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }
}
