<?php

namespace Jtargosz\Wrapped\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class TemporaryDirectory
{
    public static function create(string $prefix = 'wrapped-'): string
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wrapped-tests';
        $directory = $base.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(6));

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        return $directory;
    }

    /**
     * Deletes a folder with everything in it. Git makes its object files
     * read-only, which Windows refuses to delete until they are writable.
     */
    public static function delete(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $path = $item->getPathname();

            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($path);

                continue;
            }

            @chmod($path, 0666);
            @unlink($path);
        }

        @rmdir($directory);
    }
}
