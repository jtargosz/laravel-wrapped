<?php

namespace Jtargosz\Wrapped\Project;

/**
 * The name on the slides: config, then APP_NAME, then composer.json, then
 * the folder. Skeleton defaults ("Laravel", "laravel/laravel") are skipped,
 * because nobody wants "Laravel Wrapped 2026" for their shop.
 */
final class ProjectName
{
    private const DEFAULTS = ['', 'laravel', 'laravel/laravel'];

    /**
     * @param  mixed  $configured  config('wrapped.name'), null when summarizing another folder
     * @param  mixed  $appName  config('app.name'), null when summarizing another folder
     */
    public static function resolve(mixed $configured, mixed $appName, string $directory): string
    {
        foreach ([$configured, $appName] as $candidate) {
            if (is_string($candidate) && ! self::isDefault($candidate)) {
                return trim($candidate);
            }
        }

        $composer = self::fromComposer($directory);

        if ($composer !== null) {
            return $composer;
        }

        $folder = basename(rtrim(str_replace('\\', '/', $directory), '/'));

        return $folder !== '' ? $folder : 'project';
    }

    private static function fromComposer(string $directory): ?string
    {
        $file = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.'composer.json';

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        $name = is_array($data) ? ($data['name'] ?? null) : null;

        if (! is_string($name) || self::isDefault($name)) {
            return null;
        }

        $name = trim($name);
        $parts = explode('/', $name, 2);

        // "pixelfed/pixelfed" reads better as "pixelfed".
        if (count($parts) === 2 && $parts[0] === $parts[1]) {
            return $parts[1];
        }

        return $name;
    }

    private static function isDefault(string $name): bool
    {
        return in_array(strtolower(trim($name)), self::DEFAULTS, true);
    }
}
