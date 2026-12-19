<?php

namespace Jtargosz\Wrapped;

use Composer\InstalledVersions;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Wrapped
{
    public const PACKAGE = 'jtargosz/laravel-wrapped';

    public const REPOSITORY_URL = 'https://github.com/jtargosz/laravel-wrapped';

    public static function version(): string
    {
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)) {
            $version = InstalledVersions::getPrettyVersion(self::PACKAGE);

            // The root package in a fresh checkout has no tag yet.
            if ($version !== null && ! str_contains($version, 'no-version-set')) {
                return $version;
            }
        }

        return 'dev';
    }

    /**
     * Identifies the code that built a snapshot. A tagged release is its
     * version; a development checkout changes with every edited file, so
     * snapshots built by older code are not reused.
     */
    public static function buildId(): string
    {
        static $id = null;

        if ($id !== null) {
            return $id;
        }

        $version = self::version();

        if ($version !== 'dev' && ! str_starts_with($version, 'dev-') && ! str_ends_with($version, '-dev')) {
            return $id = $version;
        }

        $root = dirname(__DIR__);
        $parts = [];

        foreach (['src', 'resources', 'config'] as $folder) {
            if (! is_dir($root.'/'.$folder)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->isFile()) {
                    $parts[] = $file->getPathname().':'.$file->getSize().':'.$file->getMTime();
                }
            }
        }

        sort($parts);

        return $id = $version.'+'.substr(sha1(implode("\n", $parts)), 0, 12);
    }
}
