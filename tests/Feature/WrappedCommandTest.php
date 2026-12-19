<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Console\WrappedCommand;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Tests\TestCase;
use Jtargosz\Wrapped\Wrapped;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;

final class WrappedCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_header_shows_project_period_and_repository(): void
    {
        $repository = $this->repository();
        $repository->write('composer.json', (string) json_encode(['name' => 'acme/shop']));
        $sha = $repository->commit('Initial commit', '2026-03-02T09:15:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--year' => '2026']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Laravel Wrapped', $output);
        $this->assertStringContainsString('Laravel '.$this->app->version(), $output);
        $this->assertStringContainsString('PHP '.PHP_VERSION, $output);
        $this->assertStringContainsString('acme/shop', $output);
        $this->assertStringContainsString('2026 so far (1 Jan – 15 Dec 2026)', $output);
        $this->assertStringContainsString('main @ '.substr($sha, 0, 7), $output);
        $this->assertStringContainsString('Reading commits', $output);
        $this->assertStringContainsString('composer.lock is not committed', $output);
    }

    public function test_past_year_covers_the_whole_year(): void
    {
        $repository = $this->repository();
        $repository->commit('Initial commit', '2025-05-02T09:15:00+02:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--year' => '2025']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('2025 (1 Jan – 31 Dec 2025)', $output);
    }

    public function test_app_in_a_subfolder_is_shown(): void
    {
        $repository = $this->repository();
        $repository->write('apps/api/composer.json', '{"name": "acme/api"}');
        $repository->commit('Monorepo');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->path('apps/api')]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('acme/api', $output);
        $this->assertStringContainsString('app in apps/api/', $output);
    }

    #[DataProvider('invalidOptions')]
    public function test_invalid_period_options_exit_with_code_2(array $options, string $message): void
    {
        [$code, $output] = $this->wrapped($options);

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString($message, $output);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidOptions(): array
    {
        return [
            'month 13' => [['--from' => '2026-13-01'], '--from must be a date like 2026-03-01'],
            '30 February' => [['--to' => '2026-02-30'], '--to must be a date like 2026-03-01'],
            'year as words' => [['--year' => 'last'], '--year must be a year like 2026'],
            'future year' => [['--year' => '2027'], '--year=2027 is in the future'],
            'from after to' => [['--from' => '2026-06-01', '--to' => '2026-05-01'], 'is after --to=2026-05-01'],
            'year and range' => [['--year' => '2026', '--from' => '2026-01-01'], 'not both'],
        ];
    }

    public function test_missing_folder_exits_with_code_2(): void
    {
        $missing = $this->temporaryDirectory().DIRECTORY_SEPARATOR.'nope';

        [$code, $output] = $this->wrapped(['--path' => $missing]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('does not exist', $output);
    }

    public function test_folder_without_a_repository_exits_with_code_0_and_a_note(): void
    {
        $directory = $this->temporaryDirectory();
        $this->app->instance(Git::class, $this->isolatedGit(dirname($directory)));

        [$code, $output] = $this->wrapped(['--path' => $directory]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Repository  none', $output);
        $this->assertStringContainsString('is not inside a Git repository', $output);
        $this->assertStringContainsString('--path=/path/to/repository', $output);
    }

    public function test_future_end_date_is_capped_with_a_note(): void
    {
        $repository = $this->repository();
        $repository->commit('Initial commit', '2026-03-02T09:15:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--from' => '2026-06-01', '--to' => '2027-06-01']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('1 Jun – 15 Dec 2026', $output);
        $this->assertStringContainsString('it ends today, 2026-12-15', $output);
    }

    public function test_activity_is_listed_and_the_snapshot_saved(): void
    {
        $repository = $this->repository();
        $repository->write('app/Models/Order.php', "<?php\n");
        $repository->commit("Add orders\n\nCo-authored-by: Cursor <cursoragent@cursor.com>", '2026-03-20T22:15:00+01:00');
        $repository->write('app/Models/Order.php', "<?php\n// total\n");
        $repository->commit('Order totals', '2026-03-21T10:00:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root()]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('2 commits on 2 days.', $output);
        $this->assertStringContainsString('One person committed.', $output);
        $this->assertStringContainsString('50% of commits had an AI agent as author or co-author.', $output);
        $this->assertStringContainsString('Cursor: 1 commit', $output);
        $this->assertStringContainsString('Only for you', $output);
        $this->assertStringContainsString('Snapshot saved to', $output);

        $files = glob($this->snapshotDirectory.DIRECTORY_SEPARATOR.'2026-*.json') ?: [];
        $this->assertCount(1, $files);
        $this->assertFileExists($this->snapshotDirectory.DIRECTORY_SEPARATOR.'.gitignore');
    }

    public function test_public_json_is_valid_and_has_no_private_data(): void
    {
        $repository = $this->repository();
        $repository->write('app/Models/Order.php', "<?php\n");
        $repository->commit('PRIVATE-SUBJECT: order work for a client', '2026-03-20T22:15:00+01:00', 'PRIVATE-PERSON', 'private@example.com');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--format' => 'json', '--public' => true]);

        $this->assertSame(0, $code, $output);
        $story = json_decode($output, true);
        $this->assertIsArray($story, $output);
        $this->assertTrue($story['public']);
        $this->assertStringNotContainsString('PRIVATE-', $output);
        $this->assertStringNotContainsString($repository->root(), $output);
        $this->assertStringNotContainsString('Reading commits', $output);
    }

    public function test_markdown_is_public_without_the_public_option(): void
    {
        $repository = $this->repository();
        $repository->write('app/Models/Order.php', "<?php\n");
        $repository->commit('PRIVATE-SUBJECT: order work for a client', '2026-03-20T22:15:00+01:00', 'PRIVATE-PERSON', 'private@example.com');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--format' => 'markdown']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('## Commits', $output);
        $this->assertStringNotContainsString('PRIVATE-', $output);
        $this->assertStringNotContainsString('Reading commits', $output);
    }

    public function test_report_can_be_written_to_a_file(): void
    {
        $repository = $this->repository();
        $repository->commit('Start', '2026-03-20T22:15:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));
        $file = $this->temporaryDirectory().DIRECTORY_SEPARATOR.'out'.DIRECTORY_SEPARATOR.'wrapped.json';

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--format' => 'json', '--output' => $file]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Report written to', $output);
        $this->assertFalse(json_decode((string) file_get_contents($file), true)['public']);
    }

    #[DataProvider('badOptions')]
    public function test_bad_format_or_hide_exits_with_code_2(array $options, string $message): void
    {
        [$code, $output] = $this->wrapped($options);

        $this->assertSame(2, $code);
        $this->assertStringContainsString($message, $output);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function badOptions(): array
    {
        return [
            'format' => [['--format' => 'xml'], 'Unknown --format "xml". Use one of: console, json, agent, markdown.'],
            'agent and public' => [['--format' => 'agent', '--public' => true], '--format=agent is the private fix list and cannot be combined with --public.'],
            'hide' => [['--hide' => 'emails'], 'Unknown --hide value: emails.'],
            'card format' => [['--cards' => 'cards', '--card-format' => 'poster'], 'Unknown --card-format "poster". Use one of: story, square, og, all.'],
        ];
    }

    public function test_cards_are_written_with_a_readme_snippet(): void
    {
        $repository = $this->repository();
        $repository->write('app/Models/Order.php', "<?php\n");
        $repository->commit('Add orders', '2026-03-20T22:15:00+01:00', 'PRIVATE-Ada');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));
        $directory = $this->temporaryDirectory().DIRECTORY_SEPARATOR.'cards';

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--cards' => $directory, '--card-format' => 'all']);

        $this->assertSame(0, $code, $output);
        $files = array_map('basename', glob($directory.DIRECTORY_SEPARATOR.'*.svg') ?: []);
        sort($files);

        $this->assertContains('intro-og.svg', $files);
        $this->assertContains('commits-story.svg', $files);
        $this->assertContains('outro-square.svg', $files);
        $this->assertSame(0, count($files) % 3);
        // The people slide is private: no card, and no name on any card.
        $this->assertSame([], preg_grep('/^people-/', $files));

        foreach ($files as $file) {
            $this->assertStringNotContainsString('PRIVATE-Ada', (string) file_get_contents($directory.DIRECTORY_SEPARATOR.$file), $file);
        }

        $this->assertStringContainsString(count($files).' cards written to '.$directory.'.', $output);
        $this->assertStringContainsString('<p align="center">', $output);
        $this->assertMatchesRegularExpression('#<img src="[^"]*/intro-og\.svg" alt="[^"]+" width="48%">#', $output);
        $this->assertStringContainsString('Made with <a href="https://github.com/jtargosz/laravel-wrapped">Laravel Wrapped</a>', $output);
        // The cards take the place of the story in the terminal.
        $this->assertStringNotContainsString('Only for you', $output);
    }

    public function test_readme_snippet_links_cards_relative_to_the_app(): void
    {
        $repository = $this->repository();
        $repository->commit('Initial commit', '2026-03-20T22:15:00+01:00');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root(), '--cards' => $repository->path('docs/wrapped'), '--card-format' => 'story']);

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($repository->path('docs/wrapped/intro-story.svg'));
        $this->assertStringContainsString('<img src="docs/wrapped/intro-story.svg"', $output);
        $this->assertStringContainsString('width="32%"', $output);
    }

    public function test_unknown_section_exits_with_code_2(): void
    {
        [$code, $output] = $this->wrapped(['--only' => 'activity,nope']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Unknown section: nope. Valid sections: activity, codebase, dependencies, composer-security, npm-security, support, secrets, code-security, crypto, sensitive-data, db-encryption.', $output);
    }

    public function test_demo_needs_no_git_database_or_network_and_saves_nothing(): void
    {
        // A Git that cannot run and no database: the demo must not touch either.
        $this->app['config']->set('wrapped.git.binary', '/nonexistent/git');
        $this->app['config']->set('database.default', 'nope');

        [$code, $output] = $this->wrapped(['--demo' => true]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Project     Acme Health', $output);
        $this->assertStringContainsString('demo: a fictional clinic, without Git, database or network', $output);
        $this->assertStringContainsString('Upgraded from Laravel 12 to 13 on 24 Mar 2026.', $output);
        $this->assertStringContainsString('1 SQL injection risk fixed', $output);
        $this->assertStringContainsString('Only for you', $output);
        $this->assertStringContainsString('Acme Health is fictional.', $output);
        $this->assertStringNotContainsString('Snapshot saved', $output);
        $this->assertSame([], glob($this->snapshotDirectory.DIRECTORY_SEPARATOR.'*.json') ?: []);
    }

    public function test_demo_matches_the_schema_and_has_every_part(): void
    {
        $schema = json_decode((string) file_get_contents(__DIR__.'/../../resources/schema/story-v1.schema.json'));

        foreach ([['--demo' => true, '--format' => 'json'], ['--demo' => true, '--format' => 'json', '--public' => true]] as $options) {
            [$code, $output] = $this->wrapped($options);
            $this->assertSame(0, $code, $output);
            $result = (new Validator)->validate(json_decode($output), $schema);
            $this->assertTrue($result->isValid(), (string) json_encode($result->error() !== null ? (new ErrorFormatter)->format($result->error()) : []));
        }

        [, $json] = $this->wrapped(['--demo' => true, '--format' => 'json']);
        $story = json_decode($json, true);
        $ids = array_column($story['slides'], 'id');

        // When a section changes its data, the demo must be written again: tests/Fixtures/demo/make-snapshot.php.
        foreach (['commits', 'rhythm', 'ai', 'laravel', 'built', 'security-patched', 'supply-chain', 'secrets-clean', 'code-fixed', 'crypto-status', 'privacy-shipped', 'badges', 'outro',
            'people', 'code-open', 'sensitive-details', 'db-encryption', 'quantum-matrix', 'security-open', 'resolutions'] as $id) {
            $this->assertContains($id, $ids);
        }

        foreach ($story['sections'] as $id => $section) {
            $this->assertSame('ok', $section['status'], $id);
        }

        $this->assertSame(Wrapped::version(), $story['meta']['tool']['version']);
    }

    public function test_demo_agent_report_and_markdown(): void
    {
        [$code, $agent] = $this->wrapped(['--demo' => true, '--format' => 'agent']);

        $this->assertSame(0, $code, $agent);
        $this->assertStringStartsWith("# Laravel Wrapped: fixes for Acme Health (2026)\n", $agent);
        $this->assertStringContainsString('> Demo data: a fictional clinic.', $agent);
        $this->assertStringContainsString('### 1. Update laravel/framework to 13.5.3', $agent);
        $this->assertStringContainsString('Encrypt patients.clinical_notes', $agent);
        $this->assertStringContainsString('- Ask first: a column type change and a data migration', $agent);

        [$code, $markdown] = $this->wrapped(['--demo' => true, '--format' => 'markdown']);

        $this->assertSame(0, $code, $markdown);
        $this->assertStringStartsWith("# Acme Health · 2026 Wrapped\n", $markdown);
        $this->assertStringNotContainsString('Maya Chen', $markdown);
        $this->assertStringNotContainsString('clinical_notes', $markdown);
        $this->assertStringNotContainsString('DEMO-2026-0107', $markdown);
    }

    public function test_markdown_and_agent_reports_can_be_written_to_files(): void
    {
        $directory = $this->temporaryDirectory();

        [$code, $output] = $this->wrapped(['--demo' => true, '--format' => 'markdown', '--output' => $directory.'/wrapped.md']);
        $this->assertSame(0, $code, $output);
        [$code, $output] = $this->wrapped(['--demo' => true, '--format' => 'agent', '--output' => $directory.'/fixes.md', '--cards' => $directory.'/cards']);
        $this->assertSame(0, $code, $output);

        $this->assertStringStartsWith('# Acme Health · 2026 Wrapped', (string) file_get_contents($directory.'/wrapped.md'));
        $this->assertStringStartsWith('# Laravel Wrapped: fixes for Acme Health', (string) file_get_contents($directory.'/fixes.md'));
        $this->assertFileExists($directory.'/cards/security-patched-og.svg');
        $this->assertFileDoesNotExist($directory.'/cards/resolutions-og.svg');
    }

    public function test_a_low_memory_limit_is_raised_and_a_higher_one_kept(): void
    {
        $before = (string) ini_get('memory_limit');

        try {
            foreach (['128M' => '512M', '2G' => '2G', '-1' => '-1', '600000000' => '600000000'] as $limit => $expected) {
                ini_set('memory_limit', $limit);
                WrappedCommand::raiseMemoryLimit();
                $this->assertSame($expected, ini_get('memory_limit'), $limit);
            }
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    public function test_names_from_the_repository_are_printed_literally(): void
    {
        $repository = $this->repository();
        $repository->write('composer.json', (string) json_encode(['name' => 'acme/<error>shop</error>']));
        $repository->commit('Initial commit');
        $this->app->instance(Git::class, $this->isolatedGit(dirname($repository->root())));

        [$code, $output] = $this->wrapped(['--path' => $repository->root()]);

        $this->assertSame(0, $code, $output);
        // Console tags from the repository are text, not formatting.
        $this->assertStringContainsString('acme/<error>shop</error>', $output);
    }
}
