<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Jtargosz\Wrapped\Security\ComposerVersions;
use Jtargosz\Wrapped\Security\PackagistAdvisories;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Tests\TestCase;

final class PackagistAdvisoriesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_recorded_laravel_advisories_from_9_december(): void
    {
        $this->fakePackagist();

        $lookup = $this->packagist()->lookup(['laravel/framework']);
        $advisories = $lookup->advisories['laravel/framework'];
        $hits = array_filter($advisories, static fn ($advisory): bool => ComposerVersions::affects($advisory->affected, 'v13.45.0'));
        $december = array_filter($hits, static fn ($advisory): bool => $advisory->published === '2026-12-09');

        $this->assertTrue($lookup->complete());
        $this->assertCount(63, $advisories);
        // The six medium advisories of 9 December, fixed in 13.46.0.
        $this->assertCount(6, $hits);
        $this->assertCount(6, $december);
        $this->assertSame(['medium'], array_values(array_unique(array_map(static fn ($advisory): ?string => $advisory->severity, $hits))));
        $this->assertSame([], array_filter($advisories, static fn ($advisory): bool => ComposerVersions::affects($advisory->affected, 'v13.46.0') && $advisory->published === '2026-12-09'));

        $first = array_values($december)[0];
        $this->assertStringStartsWith('GHSA-', (string) $first->ghsa);
        $this->assertStringStartsWith('https://github.com/laravel/framework/security/advisories/', (string) $first->link);
    }

    public function test_packages_go_in_posts_of_100_with_the_package_user_agent(): void
    {
        $this->fakePackagist();
        $packages = array_map(static fn (int $i): string => sprintf('acme/package-%03d', $i), range(1, 230));

        $lookup = $this->packagist()->lookup($packages);

        $this->assertCount(230, $lookup->advisories);
        Http::assertSentCount(3);
        Http::assertSent(static function (Request $request): bool {
            $sent = (array) ($request->data()['packages'] ?? []);

            return $request->method() === 'POST'
                && str_starts_with($request->header('User-Agent')[0] ?? '', 'jtargosz/laravel-wrapped/')
                && count($sent) <= 100
                // Names only: no versions leave the machine.
                && array_filter($sent, static fn (string $name): bool => ! preg_match('#^acme/package-\d{3}$#', $name)) === [];
        });
    }

    public function test_unknown_packages_are_reported(): void
    {
        $this->fakePackagist(['acme/private']);

        $lookup = $this->packagist()->lookup(['acme/private', 'laravel/framework']);

        $this->assertSame(['acme/private'], $lookup->unknown);
        $this->assertArrayNotHasKey('acme/private', $lookup->advisories);
        $this->assertTrue($lookup->complete());
    }

    public function test_answers_are_reused_for_24_hours(): void
    {
        $this->fakePackagist();
        $this->packagist()->lookup(['laravel/framework']);
        $this->packagist()->lookup(['laravel/framework']);

        Http::assertSentCount(1);

        $this->app->instance(Clock::class, FixedClock::at('2026-12-16 10:00:01'));
        $this->packagist()->lookup(['laravel/framework']);

        Http::assertSentCount(2);
        $this->assertFileExists($this->snapshotDirectory.'/cache/packagist-advisories.json');
        $this->assertSame("*\n", file_get_contents($this->snapshotDirectory.'/.gitignore'));
    }

    public function test_offline_uses_saved_answers_only(): void
    {
        $this->fakePackagist();
        $this->packagist()->lookup(['laravel/framework']);
        $this->app->instance(Clock::class, FixedClock::at('2027-02-01 10:00:00'));

        $lookup = $this->packagist()->lookup(['laravel/framework', 'acme/new'], true);

        Http::assertSentCount(1);
        $this->assertArrayHasKey('laravel/framework', $lookup->advisories);
        $this->assertTrue($lookup->fromCache);
        $this->assertSame(['acme/new'], $lookup->unchecked);
        $this->assertSame('Offline: Packagist was not asked.', $lookup->error);
    }

    public function test_a_failure_leaves_packages_unchecked_without_server_details(): void
    {
        Http::fake(static fn () => throw new ConnectionException('cURL error 28: timed out after 10001 ms for https://packagist.org/secret'));

        $lookup = $this->packagist()->lookup(['laravel/framework']);

        $this->assertFalse($lookup->complete());
        $this->assertSame(['laravel/framework'], $lookup->unchecked);
        $this->assertStringStartsWith('Packagist could not be reached (', (string) $lookup->error);
        $this->assertStringNotContainsString('secret', (string) $lookup->error);
    }

    public function test_server_errors_fall_back_to_older_answers(): void
    {
        $calls = 0;
        Http::fake(static function () use (&$calls) {
            return $calls++ === 0 ? Http::response(['advisories' => ['laravel/framework' => []]]) : Http::response('busy', 503);
        });
        $this->packagist()->lookup(['laravel/framework']);
        $this->app->instance(Clock::class, FixedClock::at('2026-12-20 10:00:00'));

        $lookup = $this->packagist()->lookup(['laravel/framework']);

        $this->assertSame(2, $calls);

        $this->assertTrue($lookup->complete());
        $this->assertTrue($lookup->fromCache);
        $this->assertSame('2026-12-15T10:00:00+00:00', $lookup->checkedAt);
    }

    private function packagist(): PackagistAdvisories
    {
        return $this->app->make(PackagistAdvisories::class);
    }
}
