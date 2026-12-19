<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * Reads composer.lock into its packages.
 */
final class ComposerLock
{
    /**
     * @return array<string, LockedPackage>|null null when the content is not a lock file
     */
    public static function parse(string $content): ?array
    {
        $data = json_decode($content, true);

        if (! is_array($data) || (! isset($data['packages']) && ! isset($data['packages-dev']))) {
            return null;
        }

        $packages = [];

        foreach (['packages' => false, 'packages-dev' => true] as $key => $dev) {
            foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $package) {
                if (! is_array($package) || ! is_string($package['name'] ?? null) || ! is_string($package['version'] ?? null)) {
                    continue;
                }

                $name = strtolower($package['name']);
                $packages[$name] = new LockedPackage($name, $package['version'], $dev, [
                    'source' => self::origin($package['source'] ?? null),
                    'dist' => self::origin($package['dist'] ?? null),
                ]);
            }
        }

        ksort($packages);

        return $packages;
    }

    /**
     * @return array{type: string, url: string}|null
     */
    private static function origin(mixed $origin): ?array
    {
        if (! is_array($origin) || ! is_string($origin['type'] ?? null)) {
            return null;
        }

        return ['type' => $origin['type'], 'url' => is_string($origin['url'] ?? null) ? $origin['url'] : ''];
    }
}
