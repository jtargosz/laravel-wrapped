<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Jtargosz\Wrapped\Tests\TestCase;

/**
 * The files Laravel Boost installs from resources/boost: a guideline that
 * Boost renders with Blade, and a skill with YAML frontmatter.
 */
final class BoostTest extends TestCase
{
    private const ROOT = __DIR__.'/../../resources/boost';

    public function test_guideline_renders_as_blade(): void
    {
        $source = (string) file_get_contents(self::ROOT.'/guidelines/core.blade.php');
        // Boost passes $assist; the guideline does not need it.
        $rendered = Blade::render($source, ['assist' => null]);

        $this->assertStringStartsWith('## Laravel Wrapped', $rendered);
        $this->assertStringContainsString('php artisan wrapped --format=agent', $rendered);
        $this->assertStringContainsString("```bash\nphp artisan wrapped --format=agent", $rendered);
        $this->assertStringNotContainsString('@verbatim', $rendered);
        $this->assertStringNotContainsString('@endverbatim', $rendered);
        // Short: it goes into every agent's context.
        $this->assertLessThan(260, str_word_count($rendered));
    }

    public function test_skill_has_valid_frontmatter_and_the_trigger_phrases(): void
    {
        $source = (string) file_get_contents(self::ROOT.'/skills/laravel-wrapped/SKILL.md');
        $this->assertSame(1, preg_match('/\A---\n(.*?)\n---\n/s', $source, $match), 'The skill must start with a --- frontmatter block.');
        $frontmatter = $this->frontmatter($match[1]);

        $this->assertSame('laravel-wrapped', $frontmatter['name']);
        $this->assertSame('MIT', $frontmatter['license']);
        $this->assertSame(['author' => 'jtargosz'], $frontmatter['metadata']);
        $this->assertLessThanOrEqual(1024, strlen($frontmatter['description']));

        foreach (['year in review', 'wrapped', 'recap', 'what did we ship', 'annual report', 'security summary', 'did we leak keys', 'SQL injection', 'health data', 'GDPR', 'encryption coverage', 'post-quantum', 'quantum readiness'] as $phrase) {
            $this->assertStringContainsString($phrase, $frontmatter['description']);
        }

        $body = substr($source, strlen($match[0]));
        $this->assertStringContainsString('php artisan wrapped --format=agent', $body);
        $this->assertStringContainsString('Rewrite Git history or force push', $body);
    }

    /**
     * The subset of YAML the skill uses: "key: value" with a double-quoted
     * or plain value, and one nested mapping. A double-quoted YAML string
     * without escapes other than \" and \\ is also a JSON string, so it is
     * checked with json_decode.
     *
     * @return array<string, mixed>
     */
    private function frontmatter(string $yaml): array
    {
        $data = [];
        $parent = null;

        foreach (explode("\n", $yaml) as $line) {
            $this->assertSame(1, preg_match('/^( {2})?([a-z][a-z_-]*):(?: (.+))?$/', $line, $parts), 'Not a key: value line: '.$line);
            [$nested, $key, $value] = [$parts[1] !== '', $parts[2], $parts[3] ?? null];

            if ($value !== null && str_starts_with($value, '"')) {
                $value = json_decode($value, false, 2, JSON_THROW_ON_ERROR);
            } elseif ($value !== null) {
                // A plain scalar must not hold characters that end or change it.
                $this->assertDoesNotMatchRegularExpression('/: |\s#|^[\'&*!|>%@`\[{]/', $value, $line);
            }

            if ($nested) {
                $this->assertNotNull($parent, 'Nested line without a parent: '.$line);
                $data[$parent][$key] = $value;
            } else {
                $data[$key] = $value ?? [];
                $parent = $value === null ? $key : null;
            }
        }

        return $data;
    }
}
