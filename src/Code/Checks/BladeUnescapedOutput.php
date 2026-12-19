<?php

namespace Jtargosz\Wrapped\Code\Checks;

use Jtargosz\Wrapped\Code\BladeEchoAnalyzer;
use Jtargosz\Wrapped\Code\BladeScanner;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\CodeIssue;

/**
 * Reports {!! !!} echoes whose value can hold user input. Which values are
 * safe is decided by BladeEchoAnalyzer from the syntax tree of the echo.
 *
 * Copied from laravel-scorecard (Checks\Security\BladeUnescapedOutput); the check logic is
 * unchanged, the metadata is trimmed to what Wrapped shows.
 */
final class BladeUnescapedOutput implements CodeCheck
{
    private const ECHO = '/\{!!\s*(.*?)\s*!!\}/s';

    /**
     * Views published from packages, such as Laravel's mail templates,
     * which print pre-rendered HTML on purpose.
     */
    private const PUBLISHED_VIEWS = 'resources/views/vendor/';

    public function id(): string
    {
        return 'blade-unescaped-output';
    }

    public function label(): string
    {
        return 'XSS risk';
    }

    public function title(): string
    {
        return 'Blade escapes the values it prints';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function precision(): string
    {
        return 'medium';
    }

    public function why(): string
    {
        return '{!! !!} prints a value without escaping. If it holds anything a user typed, such as a name or a comment, a script tag in it runs in the browser of everyone who opens the page (XSS). Views published from packages into resources/views/vendor are not checked, because they print pre-rendered HTML on purpose; review your own changes to them by hand.';
    }

    public function needle(): string
    {
        return '/\{!!/';
    }

    public function fixSteps(): array
    {
        return [
            'Print the value with {{ }}, which escapes it.',
            'For data passed to JavaScript, use `{{ Js::from($data) }}` or `@json($data)` instead of `{!! json_encode($data) !!}`.',
            'If the value must be HTML, clean it in the view with mews/purifier (`{!! clean($html) !!}`) or stevebauman/purify (`{!! Purify::clean($html) !!}`). The check accepts both when the package is installed. HTML cleaned before it was saved stays reported until someone on the team silences it with a wrapped-ignore comment that says how it is cleaned.',
            'For HTML that your own helper builds from trusted values, the team can add a pattern for that helper to code.blade_safe_expressions in config/wrapped.php, for example `markdown(*)`. A pattern covers one variable or call; the rest of the expression around it is still checked.',
        ];
    }

    public function falsePositives(): array
    {
        return [
            'HTML that the app cleans with a sanitizer before saving it, or with a sanitizer other than mews/purifier and stevebauman/purify.',
            "A translation parameter that is safe in a way the check cannot see, such as the result of your own helper: __('Posted by :user', ['user' => profile_link(\$user)]). Parameters made with e(), route(), __() or fixed strings are accepted.",
            'The terms and privacy pages of Laravel Jetstream, which print Markdown from resources/markdown with {!! $terms !!} and {!! $policy !!}. Add both to blade_safe_expressions.',
            'HTML built by your own helpers or components from trusted values. Add such expressions to blade_safe_expressions.',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        $patterns = array_map(
            [self::class, 'toRegex'],
            $code->safeExpressions()
        );

        // A clean() of another package, or of the app, may well return its input unchanged.
        $analyzer = new BladeEchoAnalyzer($patterns, static fn (string $package): bool => $code->isInstalled($package));
        $issues = [];

        foreach ($code->bladeFiles() as $file) {
            if (str_starts_with($file->path, self::PUBLISHED_VIEWS)) {
                continue;
            }

            foreach (BladeScanner::find($file, self::ECHO) as $found) {
                preg_match(self::ECHO, $found['match'], $match);
                $source = trim($match[1] ?? '');

                // The source as written, so a // comment cannot swallow the rest of the line.
                if ($analyzer->isSafe($source)) {
                    continue;
                }

                $expression = (string) preg_replace('/\s+/', ' ', $source);
                $issues[] = CodeIssue::at($file, $found['line'], sprintf('{!! %s !!} prints without escaping.', $expression));
            }
        }

        return $issues;
    }

    /**
     * A blade_safe_expressions pattern as a regex: * matches any text
     * without a comma, so markdown(*) matches markdown($post->body) but not
     * markdown($a, $b).
     */
    private static function toRegex(string $pattern): string
    {
        $parts = array_map(static fn (string $part): string => preg_quote($part, '~'), explode('*', trim($pattern)));

        return '~^'.implode('[^,]*', $parts).'$~';
    }
}
