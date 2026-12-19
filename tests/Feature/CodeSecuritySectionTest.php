<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\CodeSecuritySection;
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
use Jtargosz\Wrapped\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CodeSecuritySectionTest extends TestCase
{
    private const CONTROLLER = 'app/Http/Controllers/UserController.php';

    private const VIEW = 'resources/views/profile.blade.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_risk_added_in_february_and_fixed_in_june_counts_as_fixed(): void
    {
        $repository = $this->demo();

        $result = $this->section($repository);
        $summary = $result->data['summary'];

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertSame(['sql-injection-raw' => 1], $summary['fixedByCheck']);
        $this->assertSame(['blade-unescaped-output' => 1], $summary['openByCheck']);
        $this->assertSame(1, $summary['new']);

        $public = $this->story($result, true);
        $slide = $public->slide('code-fixed');
        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame(['1 SQL injection risk fixed'], $slide->lines);
        $this->assertNull($public->slide('code-open'));
        $this->assertContains('injection-hunter', array_column($public->badges, 'id'));

        $card = $this->app->make(CardRenderer::class)->render($public, $slide, CardFormat::Og);
        $this->assertStringContainsString('SQL injection risk fixed', $card);
        $this->assertStringNotContainsString('UserController', $card);
        $this->assertStringNotContainsString('profile.blade', $card);
    }

    public function test_new_risk_in_november_is_private_with_file_line_and_ai_origin(): void
    {
        $result = $this->section($this->demo());
        [$open] = $result->data['open'];

        $this->assertSame(self::VIEW, $open['file']);
        $this->assertSame(2, $open['line']);
        $this->assertTrue($open['new']);
        $this->assertSame('2026-11-04', $open['date']);
        $this->assertSame('Ada', $open['author']);
        $this->assertSame(['Cursor'], $open['agents']);

        $story = $this->story($result);
        $slide = $story->slide('code-open');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertSame('1 code risk is open; 1 came in this period.', $slide->lines[0]);
        $this->assertSame(self::VIEW.':2 · {!! $request->name !!} prints without escaping. · added 4 Nov 2026 by Ada with Cursor', $slide->lines[1]);
        $this->assertStringStartsWith('1 XSS risk in Blade: Print the value with {{ }}', $this->line($story->slide('resolutions')?->lines ?? [], '1 XSS'));

        $hidden = $this->story($result, false, 'files,people')->slide('code-open');
        $this->assertSame('one file · {!! $request->name !!} prints without escaping. · added 4 Nov 2026 with Cursor', $hidden?->lines[1]);
    }

    public function test_moving_a_file_is_not_fixed_and_new(): void
    {
        $repository = $this->repository();
        $repository->write('app/Reports.php', "<?php\nclass Reports {\n    public function run(\$id) {\n        return DB::select(\"select * from orders where id = \$id\");\n    }\n}\n");
        $repository->commit('Reports', '2025-11-02T10:00:00+01:00');
        $repository->move('app/Reports.php', 'app/Reports/OrderReport.php');
        $repository->write('app/Reports/OrderReport.php', "<?php\n\nclass OrderReport {\n    public function run(\$id) {\n        return DB::select(\"select * from orders where id = \$id\");\n    }\n}\n");
        $repository->commit('Move reports', '2026-05-10T10:00:00+02:00');

        $summary = $this->section($repository)->data['summary'];

        $this->assertSame(0, $summary['fixed']);
        $this->assertSame(0, $summary['new']);
        $this->assertSame(1, $summary['open']);
    }

    public function test_both_suppression_comments_work(): void
    {
        $repository = $this->repository();
        $repository->write('app/A.php', "<?php\nDB::raw(\"lower(\$a)\"); // wrapped-ignore sql-injection-raw: column from a fixed list\n// scorecard-ignore sql-injection-raw: checked above\nDB::raw(\"lower(\$b)\");\nDB::raw(\"lower(\$c)\"); // wrapped-ignore sql-injection-raw\n");
        $repository->commit('A', '2026-03-02T10:00:00+01:00');

        $result = $this->section($repository);

        $this->assertSame(2, $result->data['suppressed']);
        $this->assertSame(1, $result->data['summary']['open']);
        $this->assertSame(5, $result->data['open'][0]['line']);
        $this->assertStringContainsString('wrapped-ignore sql-injection-raw has no reason', implode("\n", array_column($result->notes, 'message')));
    }

    /**
     * @param  list<string>  $messages
     */
    #[DataProvider('commitMessages')]
    public function test_security_commits(array $messages, int $count, int $advisories): void
    {
        $repository = $this->repository();

        foreach ($messages as $index => $message) {
            $repository->write('file'.$index.'.txt', $message);
            $repository->commit($message, sprintf('2026-04-%02dT10:00:00+02:00', $index + 1));
        }

        $commits = $this->section($repository)->data['commits'];

        $this->assertSame($count, $commits['count']);
        $this->assertSame($advisories, $commits['advisories']);
    }

    /**
     * @return array<string, array{list<string>, int, int}>
     */
    public static function commitMessages(): array
    {
        return [
            'security fixes' => [[
                'Fix XSS in comments', 'Bump guzzle for CVE-2026-12345', 'Patch GHSA-4829-mfp9-g3rr', 'Prevent SQL injection in search',
                'Security: rotate signing keys', 'Fix SSRF in webhooks', 'Close vulnerability in uploads', 'Add CSRF token to form', 'Fix RCE via unserialize',
            ], 9, 2],
            'lookalikes' => [[
                'Add escape key handler', 'Add security deposit field', 'Security question on signup', 'Update CSRFTOKEN constant name', 'Refactor xssfilter helper',
            ], 0, 0],
        ];
    }

    public function test_security_code_and_the_public_work_slide(): void
    {
        $repository = $this->repository();
        $repository->write('routes/web.php', "<?php\nRoute::get('/', fn () => 'x');\n");
        $repository->commit('Start', '2025-11-02T10:00:00+01:00');
        $repository->write('app/Policies/PostPolicy.php', "<?php\nclass PostPolicy {}\n");
        $repository->write('app/Providers/AppServiceProvider.php', "<?php\nRateLimiter::for('api', fn () => null);\nGate::define('admin', fn () => true);\n");
        $repository->write('routes/web.php', "<?php\nRoute::middleware(['throttle:api', 'signed'])->get('/', fn () => 'x');\n");
        $repository->commit('Security hardening', '2026-02-02T10:00:00+01:00');

        $result = $this->section($repository);
        $slide = $this->story($result, true)->slide('security-work');

        $this->assertSame(['start' => 0, 'end' => 1], $result->data['securityCode']['policies']);
        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame([
            '1 commit about security.',
            '1 new policy.',
            '1 new rate limiter.',
            '1 new throttled route.',
            '1 new signed URL.',
            '1 new gate.',
        ], $slide->lines);
    }

    public function test_uncommitted_changes_are_left_out_with_a_note(): void
    {
        $repository = $this->repository();
        $repository->write('app/A.php', "<?php\n");
        $repository->commit('A', '2026-03-02T10:00:00+01:00');
        file_put_contents($repository->path('app/A.php'), "<?php\nDB::raw(\"lower(\$a)\");\n");

        $result = $this->section($repository);

        $this->assertSame(0, $result->data['summary']['open']);
        $this->assertSame('code-uncommitted', $result->notes[0]['code']);
    }

    /**
     * The demo of the plan: whereRaw("id = $id") added in February and
     * changed to bindings in June; {!! $request->name !!} added in November
     * with Cursor as co-author.
     */
    private function demo(): GitRepoBuilder
    {
        $repository = $this->repository();
        $controller = static fn (string $query): string => "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\User;\n\nclass UserController\n{\n    public function show(\$id)\n    {\n        return User::".$query."->firstOrFail();\n    }\n}\n";

        $repository->write(self::CONTROLLER, $controller("where('id', \$id)"));
        $repository->write(self::VIEW, "<h1>{{ \$user->name }}</h1>\n");
        $repository->commit('Start', '2025-10-02T10:00:00+02:00');
        $repository->write(self::CONTROLLER, $controller('whereRaw("id = $id")'));
        $repository->commit('Faster lookup', '2026-02-11T10:00:00+01:00');
        $repository->write(self::CONTROLLER, $controller("whereRaw('id = ?', [\$id])"));
        $repository->commit('Use bindings', '2026-06-08T10:00:00+02:00');
        $repository->write(self::VIEW, "<h1>{{ \$user->name }}</h1>\n<p>Hello {!! \$request->name !!}</p>\n");
        $repository->commit("Greeting\n\nCo-authored-by: Cursor Agent <cursoragent@cursor.com>", '2026-11-04T10:00:00+01:00', 'Ada');

        return $repository;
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

        return $this->app->make(CodeSecuritySection::class)->run(new SectionContext(
            $period, $info, $clock, new Snapshot('test', 'test', []),
            config: (array) $this->app['config']->get('wrapped'),
        ));
    }

    private function story(SectionResult $code, bool $public = false, string $hide = ''): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Shop', 'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'key' => '2026', 'label' => '2026 so far']]))
            ->withSection(SectionResult::ok('activity', ['commits' => 4]))
            ->withSection($code);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, Hide::parse($hide), '2026-12-15');
    }
}
