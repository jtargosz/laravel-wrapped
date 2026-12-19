<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Report\ConsoleRenderer;
use Jtargosz\Wrapped\Report\JsonRenderer;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Badges;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Tests\Support\SnapshotFactory;
use Jtargosz\Wrapped\Tests\TestCase;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

final class StoryBuilderTest extends TestCase
{
    public function test_slides_come_in_story_order(): void
    {
        $story = $this->story(SnapshotFactory::make());

        $this->assertSame([
            'intro', 'commits', 'rhythm', 'streak', 'lines', 'hotspot', 'birthday', 'ai', 'bots',
            'laravel', 'upgrades', 'packages', 'built', 'tests', 'todos', 'security-patched', 'supply-chain', 'security-support', 'secrets-clean', 'code-fixed', 'security-work', 'crypto-status', 'privacy-shipped', 'badges', 'outro',
            'people', 'code-open', 'crypto-details', 'sensitive-details', 'db-encryption', 'quantum-matrix', 'security-open', 'supply-chain-review', 'resolutions',
        ], array_map(static fn (Slide $slide): string => $slide->id, $story->slides));
        $this->assertSame(['people', 'code-open', 'crypto-details', 'sensitive-details', 'db-encryption', 'quantum-matrix', 'security-open', 'supply-chain-review', 'resolutions'], array_map(static fn (Slide $slide): string => $slide->id, $story->privateSlides()));
    }

    public function test_player_shows_private_slides_before_the_outro(): void
    {
        $ids = array_map(static fn (Slide $slide): string => $slide->id, $this->story(SnapshotFactory::make())->playOrder());

        $this->assertSame('outro', $ids[count($ids) - 1]);
        $this->assertSame('resolutions', $ids[count($ids) - 2]);
        $this->assertSame('intro', $ids[0]);
        $this->assertCount(count($this->story(SnapshotFactory::make())->slides), $ids);
    }

    public function test_texts_read_well(): void
    {
        $story = $this->story(SnapshotFactory::make());

        $this->assertSame('Acme Shop · 2026 so far Wrapped', $story->slide('intro')?->title);
        $this->assertSame(['220 commits on 151 days.', '3 people committed.', 'March 2026 was the busiest month.'], $story->slide('commits')?->lines);
        $this->assertSame('Most commits landed on Tuesdays around 14:00.', $story->slide('rhythm')?->lines[0]);
        $this->assertSame('14 days in a row, 2 Mar – 15 Mar 2026.', $story->slide('streak')?->lines[0]);
        $this->assertSame('The first commit was made on 2 Apr 2019, 7 years ago.', $story->slide('birthday')?->lines[0]);
        $this->assertSame(['38% of commits had an AI agent as author or co-author.', 'Claude Code: 60 commits', 'Cursor: 24 commits'], $story->slide('ai')?->lines);
        $this->assertSame(['Upgraded from Laravel 12 to 13 on 20 Mar 2026.', 'From 12.40.0 to 13.46.0.'], $story->slide('laravel')?->lines);
        $this->assertSame(['tailwindcss 3.4.17 → 4.0.0'], $story->slide('upgrades')?->lines);
        $this->assertSame(['12 migrations', '5 models', '3 Livewire components', '4 Filament classes', '9 test files'], $story->slide('built')?->lines);
        $this->assertSame(['From 140 to 212 tests: 72 more.'], $story->slide('tests')?->lines);
        $this->assertSame('From 30 to 18 TODOs: 12 cleared.', $story->slide('todos')?->lines[0]);
        $this->assertSame(['PRIVATE-Ada: 150 commits', 'Bob Builder: 60 commits', 'Cy: 10 commits'], $story->slide('people')?->lines);
        $this->assertSame([
            '6 known vulnerabilities in Composer packages were patched by updates.',
            'Median time to patch: 3 days after publication.',
            '1 was patched before it was even published.',
            'Severity: 1 high, 5 medium.',
        ], $story->slide('security-patched')?->lines);
        $this->assertSame('6', $story->slide('security-patched')?->headline);
        $this->assertSame([
            'Update acme/PRIVATE-pkg to 1.2.1 or later: composer update acme/PRIVATE-pkg --with-dependencies',
            'Then check with: composer audit',
            '1 XSS risk in Blade: Print the value with {{ }}, which escapes it.',
            'A finding that is safe in a way the check cannot see: add // wrapped-ignore <check>: <why> on its line.',
            'Add to the post-quantum migration inventory: Passport (RSA), 1 RSA or elliptic-curve call in code. Keep tokens short-lived (for Passport, Passport::tokensExpireIn()) and check that these libraries support ML-DSA (FIPS 204) before 2030.',
            'Add the encrypted cast to patients.PRIVATE_diagnosis. The column must be TEXT or larger, existing rows must be encrypted in batches after a backup, and encrypted values can no longer be searched or sorted in SQL. Plan it with the team and never run it straight on production.',
            'Stop writing patients.PRIVATE_diagnosis to the log (app/Http/Controllers/PRIVATE-PatientController.php:42): log the record id, or mask the value.',
            'Add PRIVATE_diagnosis to $hidden in Patient, so toArray() and JSON responses leave them out.',
            'Data you do not keep cannot be decrypted later: delete what is no longer needed, for example with Prunable models and php artisan model:prune.',
        ], $story->slide('resolutions')?->lines);
        $this->assertSame(['1 SQL injection risk fixed'], $story->slide('code-fixed')?->lines);
        $this->assertSame(['4 commits about security.', '2 CVEs or GHSAs mentioned.', '3 new policies.', '1 new rate limiter.'], $story->slide('security-work')?->lines);
        $this->assertSame('acme/PRIVATE-pkg 1.2.0: PRIVATE-ADVISORY PKSA-PRIVATE-1 (critical, published 1 Dec 2026)', $story->slide('security-open')?->lines[1]);
    }

    public function test_support_is_private_when_a_day_went_without_security_fixes(): void
    {
        $story = $this->story(SnapshotFactory::make(['support' => [
            'laravel' => [
                'version' => '10.48.29', 'major' => 10, 'status' => 'known', 'securityUntil' => '2025-02-04', 'bugFixesUntil' => '2024-08-06',
                'supported' => false, 'unsupportedDays' => 349, 'unsupported' => ['10' => 349],
            ],
            'php' => null,
            'next' => null,
        ]]));
        $slide = $story->slide('security-support');

        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertSame(['Laravel 10 has had no security fixes since 4 Feb 2025.', '349 days on Laravel 10 without security fixes.'], $slide->lines);
        $this->assertContains('Laravel 10 gets no security fixes; upgrade to Laravel 11: https://laravel.com/docs/11.x/upgrade', $story->slide('resolutions')?->lines ?? []);
        $this->assertNull($this->story(SnapshotFactory::make(['support' => ['laravel' => ['major' => 10, 'status' => 'known', 'securityUntil' => '2025-02-04', 'supported' => false, 'unsupportedDays' => 1, 'unsupported' => ['10' => 1]], 'php' => null, 'next' => null]]), true)->slide('security-support'));
    }

    public function test_security_badges(): void
    {
        $badges = Badges::fromFile();
        $ids = static fn (array $metrics): array => array_column($badges->earned($metrics + ['commits' => 10]), 'id');

        $this->assertContains('fast-patcher', $ids(['fast_patches' => 3]));
        $this->assertNotContains('fast-patcher', $ids(['fast_patches' => 2]));
        $this->assertContains('ahead-of-the-advisory', $ids(['patched_before' => 1]));
        $this->assertContains('always-supported', $ids(['supported_share' => 1.0]));
        $this->assertNotContains('always-supported', $ids(['supported_share' => 0.0]));
    }

    public function test_a_small_ai_share_is_not_zero_percent(): void
    {
        // Firefly III, 2026: 2 of 2,225 commits.
        $story = $this->story(SnapshotFactory::make(['activity' => ['ai' => ['commits' => 2, 'share' => 2 / 2225, 'agents' => ['Claude Code' => 2]]]]), true);
        $slide = $story->slide('ai');

        $this->assertSame('<1% of commits had an AI agent as author or co-author.', $slide->lines[0] ?? null);
        $this->assertSame('<1%', $slide?->headline);
        $this->assertStringContainsString('&lt;1%', $this->app->make(CardRenderer::class)->render($story, $slide, CardFormat::Og));
    }

    public function test_patch_badges_count_composer_and_npm_like_the_slide(): void
    {
        // Firefly III had 19 Composer and 137 npm patches before publication; the badge said 19.
        $npm = [
            SnapshotFactory::exposure('vite', 'GHSA-vite-1', 'medium', '2026-06-01', ExposureCalculator::PATCHED_BEFORE, ['daysAhead' => 10]),
            SnapshotFactory::exposure('axios', 'GHSA-axios-1', 'high', '2026-07-01', ExposureCalculator::PATCHED, ['daysToPatch' => 1]),
        ];
        $story = $this->story(SnapshotFactory::make(['npm-security' => ['exposures' => $npm]]), true);
        $badges = array_column($story->badges, 'text', 'id');

        $this->assertSame(['patched' => 8, 'patchedBefore' => 2], array_intersect_key($story->slide('security-patched')->values ?? [], ['patched' => 1, 'patchedBefore' => 1]));
        $this->assertSame('Patched before publication: 2.', $badges['ahead-of-the-advisory'] ?? null);
    }

    public function test_quiet_years_get_a_short_story(): void
    {
        $story = $this->story(SnapshotFactory::make(['activity' => [
            'commits' => 4,
            'activeDays' => 4,
            'streak' => ['days' => 2, 'from' => '2026-03-02', 'to' => '2026-03-03'],
            'lines' => ['added' => 40, 'deleted' => 2],
            'topFiles' => [['path' => 'README.md', 'commits' => 2]],
            'ai' => ['commits' => 0, 'share' => 0.0, 'agents' => []],
            'bots' => ['commits' => 1, 'dependencyCommits' => 1, 'byName' => ['Dependabot' => 1]],
        ]]));

        $ids = array_map(static fn (Slide $slide): string => $slide->id, $story->slides);

        foreach (['rhythm', 'streak', 'lines', 'hotspot', 'ai', 'bots'] as $id) {
            $this->assertNotContains($id, $ids, $id.' is below its threshold');
        }

        $this->assertContains('commits', $ids);
    }

    public function test_no_commits_means_no_commit_slides_and_no_badges(): void
    {
        $story = $this->story(SnapshotFactory::make(['activity' => ['commits' => 0, 'activeDays' => 0, 'peopleList' => []]]));

        $this->assertNull($story->slide('commits'));
        $this->assertSame([], $story->badges);
        $this->assertNull($story->slide('badges'));
    }

    public function test_the_three_strongest_badges_are_shown(): void
    {
        $story = $this->story(SnapshotFactory::make());

        $this->assertSame(['test-guardian', 'todo-slayer', 'streak-runner'], array_column($story->badges, 'id'));
        $this->assertSame('72 new tests.', $story->badges[0]['text']);
    }

    public function test_badge_rules(): void
    {
        $badges = Badges::fromFile();

        $nightOwl = static fn (array $metrics): bool => in_array('night-owl', array_column($badges->earned($metrics), 'id'), true);

        $this->assertTrue($nightOwl(['commits' => 50, 'night_share' => 0.2]));
        $this->assertFalse($nightOwl(['commits' => 50, 'night_share' => 0.19]));
        // Two late commits in a quiet year are not a habit.
        $this->assertFalse($nightOwl(['commits' => 2, 'night_share' => 1.0]));
        $this->assertCount(3, $badges->earned([
            'commits' => 100, 'night_share' => 0.5, 'weekend_share' => 0.5, 'streak_days' => 30,
            'migrations_built' => 40, 'tests_added' => 100, 'todos_removed' => 50, 'ai_share' => 0.9,
        ]));
    }

    public function test_public_story_has_no_private_detail(): void
    {
        $snapshot = SnapshotFactory::make();
        $story = $this->story($snapshot, true);

        $this->assertSame([], $story->privateSlides());
        $this->assertNull($story->slide('people'));

        $json = (new JsonRenderer)->render($story, $snapshot);
        $console = $this->console($story);

        foreach ([$json, $console] as $output) {
            $this->assertStringNotContainsString('PRIVATE-', $output);
        }

        $this->assertStringContainsString('The biggest commit changed 3,200 lines.', $console);
        $this->assertStringNotContainsString('Only for you', $console);
    }

    public function test_private_story_shows_the_details_under_only_for_you(): void
    {
        $story = $this->story(SnapshotFactory::make());
        $console = $this->console($story);

        $this->assertStringContainsString('PRIVATE-SUBJECT', $console);
        $this->assertStringContainsString('The oldest: app/PRIVATE-FILE.php line 12, from 2 Apr 2020.', $console);
        $this->assertStringContainsString('Only for you', $console);
        $this->assertGreaterThan(strpos($console, 'Only for you'), strpos($console, 'PRIVATE-Ada: 150 commits'));
    }

    public function test_hide_takes_out_more(): void
    {
        $story = $this->story(SnapshotFactory::make(), false, Hide::parse('name,people,files,numbers'));
        $console = $this->console($story);

        $this->assertStringNotContainsString('Acme Shop', $console);
        $this->assertStringContainsString('Our Laravel app · 2026 so far Wrapped', $console);
        $this->assertNull($story->slide('people'));
        $this->assertStringNotContainsString('CheckoutController', $console);
        $this->assertStringContainsString('one file changed in ~48 commits.', $console);
        $this->assertStringContainsString('~48,000 added and ~12,000 deleted.', $console);
        $this->assertSame(48000, $story->slide('lines')?->values['added']);
        $this->assertStringNotContainsString('PRIVATE-FILE', $console);
    }

    public function test_unknown_hide_flag_is_rejected(): void
    {
        $this->expectExceptionMessage('Unknown --hide value: emails. Use any of: name, people, files, numbers.');

        Hide::parse('name,emails');
    }

    public function test_json_matches_the_schema_public_and_private(): void
    {
        $snapshot = SnapshotFactory::make();
        $schema = json_decode((string) file_get_contents(__DIR__.'/../../resources/schema/story-v1.schema.json'));
        $validator = new Validator;

        foreach ([true, false] as $public) {
            $json = (new JsonRenderer)->render($this->story($snapshot, $public), $snapshot);
            $result = $validator->validate(json_decode($json), $schema);

            $this->assertTrue($result->isValid(), (string) json_encode($result->error() !== null ? (new ErrorFormatter)->format($result->error()) : []));
        }

        $private = json_decode((new JsonRenderer)->render($this->story($snapshot), $snapshot), true);
        $this->assertSame('PRIVATE-NOTE shallow', $private['notes'][0]['message']);
        $this->assertArrayHasKey('activity', $private['sections']);
    }

    public function test_schema_rejects_a_public_story_with_private_slides(): void
    {
        $schema = json_decode((string) file_get_contents(__DIR__.'/../../resources/schema/story-v1.schema.json'));
        $story = json_decode((new JsonRenderer)->render($this->story(SnapshotFactory::make(), true), SnapshotFactory::make()));
        $story->slides[] = (object) ['id' => 'people', 'layout' => 'list', 'visibility' => 'private', 'title' => 'People', 'lines' => [], 'values' => (object) []];

        $this->assertFalse((new Validator)->validate($story, $schema)->isValid());
    }

    public function test_console_output_snapshot(): void
    {
        $console = $this->console($this->story(SnapshotFactory::make()));
        $expected = __DIR__.'/../Fixtures/console/story.txt';

        if (getenv('WRAPPED_UPDATE_SNAPSHOTS') === '1') {
            file_put_contents($expected, $console);
        }

        $this->assertSame(str_replace("\r\n", "\n", file_get_contents($expected)), str_replace("\r\n", "\n", $console));
    }

    public function test_ascii_console_has_no_unicode_symbols(): void
    {
        $console = $this->console($this->story(SnapshotFactory::make(), true), false);

        $this->assertDoesNotMatchRegularExpression('/[→–−·●░▒▓█]/u', $console);
        $this->assertStringContainsString('tailwindcss 3.4.17 -> 4.0.0', $console);
    }

    private function story(Snapshot $snapshot, bool $public = false, ?Hide $hide = null): Story
    {
        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, $hide ?? new Hide, '2026-12-15');
    }

    private function console(Story $story, bool $unicode = true): string
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        (new ConsoleRenderer($unicode))->render($story, $output, static fn (string $key, array $replace = []): string => (string) trans('wrapped::story.'.$key, $replace));

        return $output->fetch();
    }
}
