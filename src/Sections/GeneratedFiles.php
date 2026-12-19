<?php

namespace Jtargosz\Wrapped\Sections;

/**
 * Files nobody writes by hand: lock files, build output, IDE helpers.
 * They are left out of line counts and hotspots, otherwise one
 * `composer update` would be "the biggest commit of the year".
 */
final class GeneratedFiles
{
    private const NAMES = [
        'composer.lock',
        'package-lock.json',
        'npm-shrinkwrap.json',
        'yarn.lock',
        'pnpm-lock.yaml',
        'bun.lock',
        'bun.lockb',
        'mix-manifest.json',
        '_ide_helper.php',
        '_ide_helper_models.php',
        '.phpstorm.meta.php',
        '.phpunit.result.cache',
    ];

    private const PREFIXES = [
        'vendor/',
        'node_modules/',
        'public/build/',
        'public/vendor/',
        'bootstrap/cache/',
        'storage/',
        '.phpunit.cache/',
    ];

    private const SUFFIXES = ['.min.js', '.min.css', '.js.map', '.css.map'];

    public static function matches(string $path): bool
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        $name = basename($path);

        if (in_array($name, self::NAMES, true)) {
            return true;
        }

        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        foreach (self::SUFFIXES as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
