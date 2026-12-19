<?php

namespace Jtargosz\Wrapped\Tests\Unit\Code;

use Jtargosz\Wrapped\Code\Suppressions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SuppressionsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array{ids: list<string>, reason: string, tool: string}|null}>
     */
    public static function comments(): array
    {
        return [
            'line comment' => ['// scorecard-ignore debug-calls-left: demo', ['ids' => ['debug-calls-left'], 'reason' => 'demo', 'tool' => 'scorecard']],
            'after code' => ['dd($x); // scorecard-ignore debug-calls-left: needed here', ['ids' => ['debug-calls-left'], 'reason' => 'needed here', 'tool' => 'scorecard']],
            'hash comment' => ['# scorecard-ignore a, b: two checks', ['ids' => ['a', 'b'], 'reason' => 'two checks', 'tool' => 'scorecard']],
            'block comment' => ['/* scorecard-ignore sql-injection-raw: constant input */', ['ids' => ['sql-injection-raw'], 'reason' => 'constant input', 'tool' => 'scorecard']],
            'blade comment' => ['{{-- scorecard-ignore blade-unescaped-output: sanitized HTML --}}', ['ids' => ['blade-unescaped-output'], 'reason' => 'sanitized HTML', 'tool' => 'scorecard']],
            'uppercase id' => ['// scorecard-ignore Debug-Calls-Left: x', ['ids' => ['debug-calls-left'], 'reason' => 'x', 'tool' => 'scorecard']],
            'no reason' => ['// scorecard-ignore debug-calls-left', ['ids' => ['debug-calls-left'], 'reason' => '', 'tool' => 'scorecard']],
            'empty reason' => ['// scorecard-ignore debug-calls-left:   ', ['ids' => ['debug-calls-left'], 'reason' => '', 'tool' => 'scorecard']],
            'in a string' => ["\$text = 'scorecard-ignore debug-calls-left: no';", null],
            'other comment' => ['// just a comment', null],
        ];
    }

    /**
     * @param  array{ids: list<string>, reason: string, tool: string}|null  $expected
     *
     * @dataProvider comments
     */
    #[DataProvider('comments')]
    public function test_parse(string $line, ?array $expected): void
    {
        $this->assertSame($expected, Suppressions::parse($line));
    }

    public function test_it_applies_to_the_same_and_the_next_line_only(): void
    {
        $suppressions = $this->suppressions(['a.php' => "<?php\n// scorecard-ignore x: why\ndd(1);\n\ndd(2);\n"]);

        $this->assertSame('why', $suppressions->reasonFor('x', 'a.php', 2));
        $this->assertSame('why', $suppressions->reasonFor('x', 'a.php', 3));
        $this->assertNull($suppressions->reasonFor('x', 'a.php', 5));
        $this->assertNull($suppressions->reasonFor('other', 'a.php', 3));
        $this->assertNull($suppressions->reasonFor('x', 'missing.php', 3));
    }

    public function test_wrapped_ignore_works_too(): void
    {
        $suppressions = $this->suppressions(['a.php' => "<?php\nDB::raw(\$sql); // wrapped-ignore sql-injection-raw: constants only\n"]);

        $this->assertSame('constants only', $suppressions->reasonFor('sql-injection-raw', 'a.php', 2));
        $this->assertSame('wrapped', Suppressions::parse('# wrapped-ignore a: b')['tool'] ?? null);
    }

    public function test_a_comment_without_a_reason_adds_one_note(): void
    {
        $notes = [];
        $suppressions = new Suppressions(
            static fn (string $path): ?string => $path === 'a.php' ? "<?php\ndd(1); // scorecard-ignore x\n" : null,
            function (string $note) use (&$notes): void {
                $notes[] = $note;
            }
        );

        $this->assertNull($suppressions->reasonFor('x', 'a.php', 2));
        $this->assertNull($suppressions->reasonFor('x', 'a.php', 2));
        $this->assertSame(['a.php:2: scorecard-ignore x has no reason, so it does not silence anything. Add one after a colon.'], $notes);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function suppressions(array $files): Suppressions
    {
        return new Suppressions(static fn (string $path): ?string => $files[$path] ?? null);
    }
}
