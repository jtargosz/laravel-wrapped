<?php

namespace Jtargosz\Wrapped\Tests\Feature\Code;

use Jtargosz\Wrapped\Code\Checks\BladeUnescapedOutput;
use Jtargosz\Wrapped\Code\Checks\CodeCheck;
use Jtargosz\Wrapped\Code\Checks\CommandInjection;
use Jtargosz\Wrapped\Code\Checks\MassAssignmentRequestAll;
use Jtargosz\Wrapped\Code\Checks\SqlInjectionRaw;
use Jtargosz\Wrapped\Code\Checks\UnguardedMassAssignment;
use Jtargosz\Wrapped\Code\Checks\UnsafeUnserialize;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\CodeScanner;
use Jtargosz\Wrapped\Code\Issue;
use PHPUnit\Framework\TestCase;

/**
 * Copied from laravel-scorecard (tests/Feature/Checks/SecurityCodeChecksTest)
 * with its fixtures (tests/Fixtures/code). Each check runs on unsafe code,
 * where every marked line must be found, and on typical safe Laravel code,
 * where nothing may be found.
 */
final class SecurityCodeChecksTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/code';

    public function test_sql_injection(): void
    {
        $this->assertFindings(new SqlInjectionRaw, [
            'User::whereRaw("id = $id")->get();',
            "DB::select('select * from users where email = '.\$request->input('email'));",
            "User::query()->orderByRaw(\$sort.' desc')->get();",
            "DB::table('users')->selectRaw(\"count(*) as total, {\$request->column}\")->get();",
            "DB::statement(sprintf('drop table %s', \$request->input('table')));",
            "User::query()->whereRaw(\$request->input('filter'))->get();",
            'DB::raw("lower($sort)");',
            "->whereRaw(\"role = '\$sort'\")",
            "DB::connection('reports')->select(\"select * from orders order by {\$sort}\");",
        ]);
    }

    public function test_sql_injection_names_request_data(): void
    {
        $messages = array_map(static fn (Issue $issue): string => $issue->message, $this->runOn('unsafe', new SqlInjectionRaw)['issues']);

        $this->assertContains('whereRaw() runs SQL taken straight from the request.', $messages);
        $this->assertContains('DB::select() builds SQL from a variable instead of using bindings.', $messages);
    }

    public function test_mass_assignment(): void
    {
        $this->assertFindings(new MassAssignmentRequestAll, [
            'User::create($request->all());',
            '$user->update(request()->all());',
            "\$user->fill(\$request->except('role'))->save();",
            "Post::firstOrCreate(['slug' => 'x'], \$request->input());",
            'Comment::insert(\Request::all());',
        ]);
    }

    public function test_unguarded_mass_assignment(): void
    {
        $this->assertFindings(new UnguardedMassAssignment, [
            '$user->forceFill($request->all())->save();',
            'User::forceCreate(request()->all());',
            'Model::unguard();',
        ]);
    }

    public function test_command_injection(): void
    {
        $this->assertFindings(new CommandInjection, [
            "exec('convert '.\$path.' out.png');",
            'shell_exec("git log {$branch}");',
            "system(sprintf('ping -c 1 %s', \$host));",
            '$listing = `ls $dir`;',
            "Process::run('tar -czf backup.tgz '.\$request->input('dir'));",
            'Process::path(base_path())->timeout(60)->run("du -sh $dir");',
            "SymfonyProcess::fromShellCommandline('rm -rf '.\$tmp);",
            'Process::command("git checkout $branch")->run();',
        ]);
    }

    public function test_unsafe_unserialize(): void
    {
        $this->assertFindings(new UnsafeUnserialize, [
            "unserialize(\$request->cookie('cart'));",
            "unserialize(\$payload, ['allowed_classes' => true]);",
            'unserialize(base64_decode($data));',
        ]);
    }

    public function test_blade_unescaped_output(): void
    {
        $this->assertFindings(new BladeUnescapedOutput, [
            '<div class="bio">{!! $user->bio !!}</div>',
            "<p>You searched for {!! request('q') !!}</p>",
            "<p>{!! __('welcome', ['name' => \$user->name]) !!}</p>",
            "<input name=\"bio\" {!! \$user->admin ? \$user->bio : '' !!}>",
            '<script>window.settings = {!! json_encode($user->settings) !!};</script>',
            "<h2 title=\"{!! \$attributes->get('title') !!}\">{{ \$user->name }}</h2>",
            '<p>{!! $bio.$posts->links() !!}</p>',
            "<p>{!! __('Hi').\$name !!}</p>",
            '<p>{!! e($a).strip_tags($b) !!}</p>',
            "<p>{!! __('Hello '.\$name) !!}</p>",
            "<div {!! \$attributes->merge(['data-id' => \$id], false) !!}></div>",
            "<a href=\"{!! url('/search?q='.\$q) !!}\">Search again</a>",
        ]);
    }

    public function test_blade_sanitizers_need_their_package(): void
    {
        $issues = $this->runOn('safe', new BladeUnescapedOutput, installed: [])['issues'];

        $this->assertSame(
            ['<div>{!! Purify::clean($exception->getMessage()) !!}</div>', "<div>{!! clean(\$post->body, 'youtube') !!}</div>"],
            array_map(static fn (Issue $issue): ?string => $issue->snippet, $issues)
        );
    }

    public function test_blade_suppression_is_reported(): void
    {
        $result = $this->runOn('safe', new BladeUnescapedOutput);

        $this->assertCount(1, $result['suppressed']);
        $this->assertSame('sanitized with HTMLPurifier when saved', $result['suppressed'][0]['reason']);
    }

    public function test_blade_safe_expressions_come_from_config(): void
    {
        $files = ['resources/views/page.blade.php' => implode("\n", [
            '<p>{!! $user->bio !!}</p>',
            '<p>{!! $user->bio.$x !!}</p>',
            "<p>{!! \$user->admin ? \$user->bio : '' !!}</p>",
            '<p>{!! markdown($post->body) !!}</p>',
            '<p>{!! $a $b !!}</p>',
        ])."\n"];

        // A pattern covers one variable or call; what is around it is still checked.
        $this->assertSame(
            ['resources/views/page.blade.php:2', 'resources/views/page.blade.php:5'],
            array_map(static fn (Issue $issue): ?string => $issue->location(), (new BladeUnescapedOutput)->scan(new CodeIndex($files, [], ['$user->bio', 'markdown(*)'])))
        );

        // An expression that does not parse is safe only when the pattern covers all of it.
        $this->assertSame(
            ['resources/views/page.blade.php:2'],
            array_map(static fn (Issue $issue): ?string => $issue->location(), (new BladeUnescapedOutput)->scan(new CodeIndex($files, [], ['$user->bio', 'markdown(*)', '$a $b'])))
        );
    }

    public function test_code_checks_report_a_precision(): void
    {
        foreach ([new SqlInjectionRaw, new CommandInjection, new BladeUnescapedOutput] as $check) {
            $this->assertSame('medium', $check->precision(), $check->id());
        }

        foreach ([new MassAssignmentRequestAll, new UnguardedMassAssignment, new UnsafeUnserialize] as $check) {
            $this->assertSame('high', $check->precision(), $check->id());
        }
    }

    public function test_the_word_filter_never_drops_a_finding(): void
    {
        foreach (['unsafe', 'safe'] as $fixture) {
            $all = CodeIndex::fromDirectory((string) realpath(self::FIXTURES.'/'.$fixture), ['app', 'database', 'resources/views'], ['mews/purifier', 'stevebauman/purify']);

            foreach (CodeScanner::checks() as $check) {
                // Straight from the check, without the filter of CodeScanner.
                $expected = array_map(static fn (Issue $issue): string => $issue->location(), $check->scan($all));
                $found = [];

                foreach ($this->files($fixture) as $path => $contents) {
                    // RevisionCode scans one file at a time, so the filter sees one file.
                    $one = new CodeIndex([$path => $contents], ['mews/purifier', 'stevebauman/purify']);

                    $result = (new CodeScanner)->scan($one, [$check]);

                    // Silenced findings count too: the check found them.
                    foreach ([...$result['issues'], ...$result['suppressed']] as $issue) {
                        $found[] = $issue['issue']->location();
                    }
                }

                sort($expected);
                sort($found);
                $this->assertSame($expected, $found, $check->id().' on '.$fixture);
            }
        }
    }

    /**
     * @return array<string, string> relative path => contents
     */
    private function files(string $fixture): array
    {
        $root = (string) realpath(self::FIXTURES.'/'.$fixture);
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
            $files[$relative] = (string) file_get_contents((string) $file);
        }

        ksort($files);

        return $files;
    }

    /**
     * @param  list<string>  $expected  snippets of the unsafe lines, in file order
     */
    private function assertFindings(CodeCheck $check, array $expected): void
    {
        $unsafe = $this->runOn('unsafe', $check)['issues'];

        $this->assertSame($expected, array_map(static fn (Issue $issue): ?string => $issue->snippet, $unsafe), $check->id().' on unsafe code');

        $safe = $this->runOn('safe', $check)['issues'];

        $this->assertSame([], array_map(static fn (Issue $issue): string => $issue->location().' '.$issue->snippet, $safe), $check->id().' false positives');
    }

    /**
     * @param  list<string>  $installed  Composer packages the app has; the fixtures use both HTML sanitizers
     * @return array{issues: list<Issue>, suppressed: list<array{check: string, issue: Issue, reason: string}>}
     */
    private function runOn(string $fixture, CodeCheck $check, array $installed = ['mews/purifier', 'stevebauman/purify']): array
    {
        $index = CodeIndex::fromDirectory((string) realpath(self::FIXTURES.'/'.$fixture), ['app', 'database', 'resources/views'], $installed);
        $result = (new CodeScanner)->scan($index, [$check]);

        return [
            'issues' => array_map(static fn (array $found): Issue => $found['issue'], $result['issues']),
            'suppressed' => $result['suppressed'],
        ];
    }
}
