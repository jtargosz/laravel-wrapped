<?php

namespace Jtargosz\Wrapped\Support;

use JsonException;

/**
 * Answers of Packagist and OSV.dev in storage/app/wrapped/cache, as JSON
 * files. They hold package names and advisories only, but sit behind the
 * same "*" .gitignore as the snapshots.
 */
final class ApiCache
{
    public function __construct(private string $directory) {}

    /**
     * @return array<string, mixed>
     */
    public function get(string $name): array
    {
        $path = $this->path($name);

        if (! is_file($path)) {
            return [];
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Writes $data; a cache that cannot be written is only slower next time.
     *
     * @param  array<string, mixed>  $data
     */
    public function put(string $name, array $data): void
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0775, true) && ! is_dir($this->directory)) {
            return;
        }

        $parent = dirname($this->directory);

        foreach ([$parent, $this->directory] as $folder) {
            if (! is_file($folder.DIRECTORY_SEPARATOR.'.gitignore')) {
                @file_put_contents($folder.DIRECTORY_SEPARATOR.'.gitignore', "*\n");
            }
        }

        $path = $this->path($name);
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json === false || @file_put_contents($temporary, $json) === false || ! @rename($temporary, $path)) {
            @unlink($temporary);
        }
    }

    private function path(string $name): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.preg_replace('/[^a-z0-9-]+/', '-', strtolower($name)).'.json';
    }
}
