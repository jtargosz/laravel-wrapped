<?php

/*
 * Builds the demo repository "acme/shop": a year with a Laravel 12 -> 13
 * upgrade, Tailwind 3 -> 4, new migrations and models, 140 -> 212 tests,
 * AI co-authors and a Dependabot commit.
 *
 * Usage: php docker/demo-repo.php /tmp/wrapped-demo/acme-shop
 */

use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\Support\TemporaryDirectory;

require __DIR__.'/../vendor/autoload.php';

$target = $argv[1] ?? '/tmp/wrapped-demo/acme-shop';
TemporaryDirectory::delete($target);
$repo = GitRepoBuilder::create($target);

$tests = static function (int $count): string {
    $methods = '';

    for ($i = 1; $i <= $count; $i++) {
        $methods .= "    public function test_case_{$i}(): void {}\n";
    }

    return "<?php\n\nclass ShopTest\n{\n{$methods}}\n";
};

$composer = static fn (string $laravel, array $extra = []): string => Locks::composer(
    ['laravel/framework' => $laravel, 'laravel/sanctum' => 'v4.1.0'] + $extra,
    ['phpunit/phpunit' => '11.5.0']
);

// 2025: the shop on Laravel 12.
$repo->write('composer.json', Locks::composerJson(['laravel/framework' => '^12.0', 'laravel/sanctum' => '^4.0', 'laravel/ui' => '^4.6']));
$repo->write('composer.lock', $composer('v12.40.0', ['laravel/ui' => 'v4.6.0']));
$repo->write('package.json', Locks::packageJson(['tailwindcss' => '^3.4', 'vite' => '^7.0']));
$repo->write('package-lock.json', Locks::npm(['node_modules/tailwindcss' => '3.4.17', 'node_modules/vite' => '7.1.0']));
$repo->write('app/Models/User.php', "<?php\n\n// TODO: split the address into its own model\nclass User {}\n");
$repo->write('database/migrations/2025_01_01_000000_create_users_table.php', "<?php\n// users\n");
$repo->write('tests/Feature/ShopTest.php', $tests(140));
$repo->commit('Start the shop', '2025-03-02T09:30:00+01:00');

// 2026.
$repo->write('database/migrations/2026_01_12_000000_create_orders_table.php', "<?php\n// orders\n");
$repo->write('app/Models/Order.php', "<?php\n\nclass Order {}\n");
$repo->commit('Add orders', '2026-01-12T22:15:00+01:00');

$repo->write('app/Models/Order.php', "<?php\n\nclass Order { public \$total; }\n");
$repo->commit("Order totals\n\nCo-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>", '2026-01-13T23:40:00+01:00');

$repo->write('tests/Feature/ShopTest.php', $tests(170));
$repo->commit("Checkout tests\n\nCo-authored-by: Cursor <cursoragent@cursor.com>", '2026-01-14T01:20:00+01:00', 'Bob Builder', 'bob@example.com');

$repo->write('composer.lock', $composer('v12.53.0', ['laravel/ui' => 'v4.6.0']));
$repo->commit('Bump laravel/framework from 12.40.0 to 12.53.0', '2026-02-11T08:00:00+01:00', 'dependabot[bot]', '49699333+dependabot[bot]@users.noreply.github.com');

$repo->write('composer.json', Locks::composerJson(['laravel/framework' => '^13.0', 'laravel/sanctum' => '^4.0', 'laravel/pulse' => '^1.4']));
$repo->write('composer.lock', $composer('v13.0.0', ['laravel/pulse' => 'v1.4.0']));
$repo->write('database/migrations/2026_03_20_000000_create_pulse_tables.php', "<?php\n// pulse\n");
$repo->commit('Upgrade to Laravel 13', '2026-03-20T16:05:00+01:00');

$repo->write('package.json', Locks::packageJson(['tailwindcss' => '^4.0', 'vite' => '^7.0']));
$repo->write('package-lock.json', Locks::npm(['node_modules/tailwindcss' => '4.0.0', 'node_modules/vite' => '7.1.0']));
$repo->write('resources/views/shop.blade.php', str_repeat("<div class=\"grid\">product</div>\n", 120));
$repo->commit('Tailwind 4 and the new shop page', '2026-04-02T10:00:00+02:00');

$repo->write('app/Models/Invoice.php', "<?php\n\n// FIXME: rounding of VAT\nclass Invoice {}\n");
$repo->write('database/migrations/2026_06_07_000000_create_invoices_table.php', "<?php\n// invoices\n");
$repo->write('app/Livewire/Cart.php', "<?php\n\nclass Cart {}\n");
$repo->write('tests/Feature/ShopTest.php', $tests(212));
$repo->commit('Invoices and the Livewire cart', '2026-06-07T11:05:00+02:00');

$repo->write('composer.lock', $composer('v13.46.0', ['laravel/pulse' => 'v1.4.0']));
$repo->commit('Laravel 13.46 with the December security fixes', '2026-12-10T17:45:00+01:00');

echo $repo->root(), "\n";
