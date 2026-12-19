<?php

namespace Jtargosz\Wrapped\Tests\Unit\Code;

use Jtargosz\Wrapped\Code\BladeEchoAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs on nikic/php-parser 4 (Laravel 9) and 5 (Laravel 13).
 */
class BladeEchoAnalyzerTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function safeExpressions(): array
    {
        return self::cases([
            'csrf_field()',
            "method_field('PUT')",
            '$users->links()',
            '$users->appends(request()->query())->links()',
            "__('Read the <a href=\"/terms\">terms</a>')",
            "trans('auth.failed')",
            'nl2br(e($comment->text))',
            'htmlspecialchars($name, ENT_QUOTES)',
            'e($a).e($b)',
            "\$on ? 'checked' : ''",
            '\App\Support\Marker::VALUE',
            'PHP_EOL',
            '(int) $count',
            '"Hello {$slot}"',
            "\$attributes->merge(['class' => 'rounded'])",
            "\$attributes->class(['btn', 'btn-primary' => \$primary])->merge(['type' => 'submit'])",
            "\$attributes->merge(['data-id' => \$id], escape: true)",
            "\$attributes->whereStartsWith('wire:model')",
            "\$attributes->filter(fn (\$value, \$key) => \$key !== 'class')",
            '$slot',
            '$qrCodeSvg',
            'Js::from($data)',
            '\Illuminate\Support\Js::from($data)',
            '$this->user->twoFactorQrCodeSvg()',
            '$view->render()',
            '$html->toHtml()',
            "\$users->links('pagination::tailwind')",
            "\$attributes->merge(['title' => __('Close'), 'class' => \$active ? 'font-bold' : 'font-normal'])",
            "\$attributes->merge(['data-id' => \$user->id, 'href' => route('users.show', \$user)])",
            "__('I agree to :terms', ['terms' => '<a href=\"'.route('terms.show').'\">'.__('Terms').'</a>'])",
            "trans('messages.welcome', ['name' => e(\$user->name)])",
            "__('Hello :name', ['name' => e(\$name)], 'pl')",
            "route('users.show', \$user)",
            "route('search', ['q' => \$q])",
            "asset('img/logo.svg')",
            "url('/about')",
            "secure_asset('app.css')",
        ]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeExpressions(): array
    {
        return self::cases([
            '$user->bio',
            "request('q')",
            "__('welcome', ['name' => \$user->name])",
            "\$user->admin ? \$user->bio : ''",
            'json_encode($user->settings)',
            "\$attributes->get('title')",
            '$attributes->first()',
            '$bio.$posts->links()',
            "__('Hi').\$name",
            'e($a).strip_tags($b)',
            "__('Hello '.\$name)",
            "\$attributes->merge(['data-id' => \$id], false)",
            "\$attributes->merge(['data-id' => \$id], escape: false)",
            '$method === null ? $attributes : $raw',
            'method_field($method)',
            'nl2br($text)',
            '"Total: {$total}"',
            "\$title ?? 'Default'",
            "\$on ?: 'none'",
            'strip_tags($html)',
            '$a $b',
            "__('welcome', \$replace)",
            "__('welcome', [...\$replace])",
            "__('welcome', ['name' => e(\$name)], \$locale)",
            "url('/search?q='.\$q)",
            'asset($path)',
            // A Markdown renderer or parser returns the HTML the user typed.
            'app(MarkdownRenderer::class)->toHtml($comment->body)',
            '$parser->render($text)',
            '$posts->links($view)',
            // merge() prints objects as is; only string defaults are escaped.
            "\$attributes->merge(['title' => str(\$q)])",
            "\$attributes->merge(['title' => new HtmlString(\$q)])",
            "\$attributes->merge(['title' => \$q ?? Str::of(\$q)])",
            // Without the package installed, clean() may be any function.
            'clean($html)',
            'Purify::clean($html)',
        ]);
    }

    public function test_sanitizers_count_only_when_their_package_is_installed(): void
    {
        $none = new BladeEchoAnalyzer;
        $purifier = new BladeEchoAnalyzer([], static fn (string $package): bool => $package === 'mews/purifier');
        $purify = new BladeEchoAnalyzer([], static fn (string $package): bool => $package === 'stevebauman/purify');

        foreach (['clean($html)', "clean(\$post->body, 'youtube')", 'Purifier::clean($html)', '\Mews\Purifier\Facades\Purifier::clean($html)'] as $expression) {
            $this->assertFalse($none->isSafe($expression), $expression);
            $this->assertTrue($purifier->isSafe($expression), $expression);
            $this->assertFalse($purify->isSafe($expression), $expression);
        }

        foreach (['Purify::clean($html)', '\Stevebauman\Purify\Facades\Purify::clean($html)'] as $expression) {
            $this->assertFalse($none->isSafe($expression), $expression);
            $this->assertFalse($purifier->isSafe($expression), $expression);
            $this->assertTrue($purify->isSafe($expression), $expression);
        }
    }

    /**
     * @dataProvider safeExpressions
     */
    #[DataProvider('safeExpressions')]
    public function test_safe_expressions(string $expression): void
    {
        $this->assertTrue((new BladeEchoAnalyzer)->isSafe($expression), $expression);
    }

    /**
     * @dataProvider unsafeExpressions
     */
    #[DataProvider('unsafeExpressions')]
    public function test_unsafe_expressions(string $expression): void
    {
        $this->assertFalse((new BladeEchoAnalyzer)->isSafe($expression), $expression);
    }

    public function test_a_pattern_covers_one_variable_or_call(): void
    {
        $analyzer = new BladeEchoAnalyzer(['~^\$user\->bio$~', '~^markdown\([^,]*\)$~']);

        $this->assertTrue($analyzer->isSafe('$user->bio'));
        $this->assertTrue($analyzer->isSafe("\$user->admin ? \$user->bio : ''"));
        $this->assertTrue($analyzer->isSafe('nl2br(markdown($post->body))'));
        $this->assertFalse($analyzer->isSafe('$user->bio.$x'));
        $this->assertFalse($analyzer->isSafe('$user->biography'));
    }

    public function test_an_expression_that_does_not_parse_needs_a_pattern_for_all_of_it(): void
    {
        $this->assertFalse((new BladeEchoAnalyzer)->isSafe('$a $b'));
        $this->assertTrue((new BladeEchoAnalyzer(['~^\$a \$b$~']))->isSafe("\$a\n    \$b"));
    }

    /**
     * @param  list<string>  $expressions
     * @return array<string, array{0: string}>
     */
    private static function cases(array $expressions): array
    {
        return array_combine($expressions, array_map(static fn (string $expression): array => [$expression], $expressions));
    }
}
