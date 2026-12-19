<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Dependencies\ComposerLock;
use Jtargosz\Wrapped\Dependencies\LockedPackage;
use Jtargosz\Wrapped\Dependencies\Manifest;
use Jtargosz\Wrapped\Dependencies\NpmLock;
use Jtargosz\Wrapped\Dependencies\Version;
use Jtargosz\Wrapped\Tests\Support\Locks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LockParsersTest extends TestCase
{
    public function test_composer_lock_lists_packages_and_dev_packages(): void
    {
        $packages = ComposerLock::parse(Locks::composer(['Laravel/Framework' => 'v13.46.0'], ['phpunit/phpunit' => '12.4.0']));

        $this->assertNotNull($packages);
        $this->assertSame(['laravel/framework', 'phpunit/phpunit'], array_keys($packages));
        $this->assertSame('v13.46.0', $packages['laravel/framework']->version);
        $this->assertFalse($packages['laravel/framework']->dev);
        $this->assertTrue($packages['phpunit/phpunit']->dev);
        $this->assertSame('zip', $packages['laravel/framework']->extra['dist']['type']);
    }

    public function test_composer_lock_rejects_other_json(): void
    {
        $this->assertNull(ComposerLock::parse('{"name": "acme/shop"}'));
        $this->assertNull(ComposerLock::parse('not json'));
    }

    public function test_npm_lock_version_3_with_nested_and_scoped_packages(): void
    {
        $packages = NpmLock::parse((string) json_encode([
            'lockfileVersion' => 3,
            'packages' => [
                '' => ['name' => 'shop'],
                'node_modules/@ctrl/tinycolor' => ['version' => '4.1.1', 'hasInstallScript' => true],
                'node_modules/lodash' => ['version' => '4.17.21', 'dev' => true],
                'node_modules/webpack/node_modules/lodash' => ['version' => '4.17.20'],
                'packages/ui' => ['version' => '1.0.0'],
                'node_modules/ui' => ['resolved' => 'packages/ui', 'link' => true],
            ],
        ]));

        $this->assertNotNull($packages);
        $this->assertSame(
            ['@ctrl/tinycolor@4.1.1', 'lodash@4.17.21', 'lodash@4.17.20'],
            array_map(static fn (LockedPackage $package): string => $package->name.'@'.$package->version, $packages)
        );
        $this->assertTrue($packages[0]->extra['installScript']);
        $this->assertSame(1, $packages[2]->extra['depth']);
        $this->assertSame(['@ctrl/tinycolor', 'lodash'], array_keys(NpmLock::topLevel($packages)));
        $this->assertSame('4.17.21', NpmLock::topLevel($packages)['lodash']->version);
    }

    public function test_npm_lock_version_2_reads_the_packages_section(): void
    {
        $packages = NpmLock::parse((string) json_encode([
            'lockfileVersion' => 2,
            'packages' => ['' => [], 'node_modules/vite' => ['version' => '7.1.0']],
            'dependencies' => ['vite' => ['version' => '6.0.0']],
        ]));

        $this->assertSame(['vite@7.1.0'], array_map(static fn (LockedPackage $package): string => $package->name.'@'.$package->version, (array) $packages));
    }

    public function test_npm_lock_version_1_walks_nested_dependencies(): void
    {
        $packages = NpmLock::parse((string) json_encode([
            'lockfileVersion' => 1,
            'dependencies' => [
                'axios' => ['version' => '0.21.1', 'resolved' => 'https://registry.npmjs.org/axios/-/axios-0.21.1.tgz'],
                'laravel-mix' => [
                    'version' => '6.0.49',
                    'dev' => true,
                    'dependencies' => ['axios' => ['version' => '0.19.2']],
                ],
                'local-lib' => ['version' => 'file:../lib'],
            ],
        ]));

        $this->assertSame(
            ['axios@0.21.1', 'axios@0.19.2', 'laravel-mix@6.0.49'],
            array_map(static fn (LockedPackage $package): string => $package->name.'@'.$package->version, (array) $packages)
        );
        $this->assertSame('0.21.1', NpmLock::topLevel((array) $packages)['axios']->version);
    }

    public function test_manifests_list_direct_dependencies(): void
    {
        $composer = Manifest::composer((string) json_encode([
            'require' => ['php' => '^8.2', 'ext-intl' => '*', 'laravel/framework' => '^13.0'],
            'require-dev' => ['pestphp/pest' => '^4.0'],
            'config' => ['platform' => ['php' => '8.2.0']],
        ]));
        $npm = Manifest::npm(Locks::packageJson(['vite' => '^7.0', 'tailwindcss' => '^4.0']));

        $this->assertSame(['laravel/framework', 'pestphp/pest'], array_keys((array) $composer['packages']));
        $this->assertTrue($composer['packages']['pestphp/pest']['dev']);
        $this->assertSame('^8.2', $composer['php']);
        $this->assertSame('8.2.0', $composer['platformPhp']);
        $this->assertSame(['tailwindcss', 'vite'], array_keys((array) $npm['packages']));
    }

    #[DataProvider('upgrades')]
    public function test_major_upgrades(string $from, string $to, bool $major): void
    {
        $this->assertSame($major, Version::isMajorUpgrade($from, $to));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function upgrades(): array
    {
        return [
            'Laravel 12 to 13' => ['v12.53.0', 'v13.0.0', true],
            'minor' => ['13.45.0', '13.46.0', false],
            'downgrade' => ['13.0.0', '12.9.0', false],
            'zero major moves with the minor' => ['0.3.9', '0.4.0', true],
            'zero patch' => ['0.4.0', '0.4.1', false],
            'zero to one' => ['0.9.0', '1.0.0', true],
            'branch' => ['dev-main', 'v2.0.0', false],
            'pre-release' => ['3.4.17', '4.0.0-beta.3', true],
        ];
    }

    public function test_versions_read_without_the_v(): void
    {
        $this->assertSame('13.46.0', Version::pretty('v13.46.0'));
        $this->assertSame('dev-main', Version::pretty('dev-main'));
        $this->assertSame(13, Version::major('v13.46.0'));
        $this->assertNull(Version::major('dev-main'));
    }
}
