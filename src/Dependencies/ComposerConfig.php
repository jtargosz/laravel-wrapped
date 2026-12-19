<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * The settings in composer.json that decide what Composer trusts: which
 * plugins may run, how unstable packages may be, whether plain HTTP is allowed.
 */
final class ComposerConfig
{
    /**
     * @return array{allowPlugins: bool|array<string, bool>|null, minimumStability: string|null, preferStable: bool, secureHttp: bool}|null
     */
    public static function parse(string $content): ?array
    {
        $data = json_decode($content, true);

        if (! is_array($data)) {
            return null;
        }

        $config = is_array($data['config'] ?? null) ? $data['config'] : [];
        $plugins = $config['allow-plugins'] ?? null;

        if (is_array($plugins)) {
            $list = [];

            foreach ($plugins as $name => $allowed) {
                $list[strtolower((string) $name)] = $allowed === true;
            }

            ksort($list);
            $plugins = $list;
        } elseif (! is_bool($plugins)) {
            $plugins = null;
        }

        return [
            'allowPlugins' => $plugins,
            'minimumStability' => is_string($data['minimum-stability'] ?? null) ? strtolower($data['minimum-stability']) : null,
            'preferStable' => ($data['prefer-stable'] ?? false) === true,
            'secureHttp' => ($config['secure-http'] ?? true) !== false,
        ];
    }

    /**
     * The packages composer.lock lists with their source and dist.
     *
     * @return array<string, array{version: string, dev: bool, source: string|null, dist: string|null}>|null
     */
    public static function lockOrigins(string $content): ?array
    {
        $packages = ComposerLock::parse($content);

        if ($packages === null) {
            return null;
        }

        return array_map(static fn (LockedPackage $package): array => [
            'version' => $package->version,
            'dev' => $package->dev,
            'source' => is_array($package->extra['source'] ?? null) ? (string) $package->extra['source']['type'] : null,
            'dist' => is_array($package->extra['dist'] ?? null) ? (string) $package->extra['dist']['type'] : null,
        ], $packages);
    }
}
