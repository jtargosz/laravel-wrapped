<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Dependencies\VersionTimeline;
use Jtargosz\Wrapped\Support\PathPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionTimelineTest extends TestCase
{
    public function test_changes_and_intervals(): void
    {
        $timeline = new VersionTimeline([
            ['date' => '2026-01-01', 'sha' => 's0', 'versions' => ['laravel/framework' => ['12.40.0'], 'laravel/ui' => ['4.6.0']]],
            ['date' => '2026-02-11', 'sha' => 's1', 'versions' => ['laravel/framework' => ['12.53.0']]],
            ['date' => '2026-03-20', 'sha' => 's2', 'versions' => ['laravel/framework' => ['13.0.0'], 'laravel/pulse' => ['1.4.0']]],
            ['date' => '2026-03-21', 'sha' => 's3', 'versions' => ['laravel/framework' => ['13.0.0'], 'laravel/pulse' => ['1.4.0']]],
        ]);

        $this->assertSame([
            ['date' => '2026-02-11', 'sha' => 's1', 'from' => '12.40.0', 'to' => '12.53.0'],
            ['date' => '2026-03-20', 'sha' => 's2', 'from' => '12.53.0', 'to' => '13.0.0'],
        ], $timeline->changes('laravel/framework'));
        $this->assertSame([['date' => '2026-03-20', 'sha' => 's2', 'from' => null, 'to' => '1.4.0']], $timeline->changes('laravel/pulse'));
        $this->assertSame(3, $timeline->updates());
        $this->assertSame(['laravel/framework', 'laravel/pulse'], array_keys($timeline->last()));

        $this->assertSame([
            ['name' => 'laravel/framework', 'version' => '12.40.0', 'from' => '2026-01-01', 'to' => '2026-02-11', 'fromSha' => 's0', 'toSha' => 's1'],
            ['name' => 'laravel/framework', 'version' => '12.53.0', 'from' => '2026-02-11', 'to' => '2026-03-20', 'fromSha' => 's1', 'toSha' => 's2'],
            ['name' => 'laravel/framework', 'version' => '13.0.0', 'from' => '2026-03-20', 'to' => null, 'fromSha' => 's2', 'toSha' => null],
            ['name' => 'laravel/pulse', 'version' => '1.4.0', 'from' => '2026-03-20', 'to' => null, 'fromSha' => 's2', 'toSha' => null],
            ['name' => 'laravel/ui', 'version' => '4.6.0', 'from' => '2026-01-01', 'to' => '2026-02-11', 'fromSha' => 's0', 'toSha' => 's1'],
        ], $timeline->intervals());
    }

    public function test_a_package_that_comes_back_gets_a_new_interval(): void
    {
        $timeline = new VersionTimeline([
            ['date' => '2026-01-01', 'sha' => null, 'versions' => []],
            ['date' => '2026-02-01', 'sha' => 'a', 'versions' => ['lodash' => ['4.17.20']]],
            ['date' => '2026-03-01', 'sha' => 'b', 'versions' => []],
            ['date' => '2026-04-01', 'sha' => 'c', 'versions' => ['lodash' => ['4.17.20', '4.17.21']]],
        ]);

        $intervals = array_map(static fn (array $i): string => $i['version'].' '.$i['from'].'..'.($i['to'] ?? 'now'), $timeline->intervals());

        $this->assertSame([
            '4.17.20 2026-02-01..2026-03-01',
            '4.17.20 2026-04-01..now',
            '4.17.21 2026-04-01..now',
        ], $intervals);
    }

    #[DataProvider('paths')]
    public function test_path_patterns(string $pattern, string $path, bool $matches): void
    {
        $this->assertSame($matches, PathPattern::matches($pattern, $path));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function paths(): array
    {
        return [
            'double star at any depth' => ['app/Models/**/*.php', 'app/Models/Billing/Invoice.php', true],
            'double star at no depth' => ['app/Models/**/*.php', 'app/Models/User.php', true],
            'single star stays in the folder' => ['routes/*.php', 'routes/api/v1.php', false],
            'braces' => ['resources/js/{Pages,pages}/**/*.{vue,tsx}', 'resources/js/pages/settings/Profile.tsx', true],
            'braces miss' => ['resources/js/{Pages,pages}/**/*.{vue,tsx}', 'resources/js/components/Button.tsx', false],
            'emoji file name' => ['resources/views/**/⚡*.blade.php', 'resources/views/components/⚡counter.blade.php', true],
            'backslashes' => ['app/Models/**/*.php', 'app\\Models\\User.php', true],
            'dots are literal' => ['tests/**/*Test.php', 'tests/Feature/OrderTestXphp', false],
        ];
    }
}
