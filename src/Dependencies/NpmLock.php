<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * Reads package-lock.json (lockfileVersion 1, 2 and 3) into its packages.
 *
 * A package can be installed in several versions at once (nested
 * node_modules), so the result is a list. The first entry for a name is
 * the top-level one, which is what `require()` finds from the app.
 */
final class NpmLock
{
    /**
     * @return list<LockedPackage>|null null when the content is not a lock file
     */
    public static function parse(string $content): ?array
    {
        $data = json_decode($content, true);

        if (! is_array($data)) {
            return null;
        }

        // Version 2 has both sections; "packages" is the complete one.
        if (is_array($data['packages'] ?? null)) {
            return self::fromPackages($data['packages']);
        }

        if (is_array($data['dependencies'] ?? null)) {
            $packages = [];
            self::fromDependencies($data['dependencies'], $packages, 0);

            return self::sorted($packages);
        }

        return null;
    }

    /**
     * Top-level packages by name.
     *
     * @param  list<LockedPackage>  $packages
     * @return array<string, LockedPackage>
     */
    public static function topLevel(array $packages): array
    {
        $top = [];

        foreach ($packages as $package) {
            if (($package->extra['depth'] ?? 0) === 0) {
                $top[$package->name] ??= $package;
            }
        }

        return $top;
    }

    /**
     * @param  array<mixed>  $entries
     * @return list<LockedPackage>
     */
    private static function fromPackages(array $entries): array
    {
        $packages = [];

        foreach ($entries as $path => $entry) {
            if (! is_string($path) || $path === '' || ! is_array($entry) || ($entry['link'] ?? false) === true) {
                continue;
            }

            $position = strrpos($path, 'node_modules/');

            // Workspace folders such as "packages/ui" are the app's own code.
            if ($position === false || ! is_string($entry['version'] ?? null)) {
                continue;
            }

            $name = substr($path, $position + strlen('node_modules/'));
            $depth = substr_count($path, 'node_modules/') - 1;

            $packages[] = new LockedPackage($name, $entry['version'], (bool) ($entry['dev'] ?? false), [
                'depth' => $depth,
                'resolved' => is_string($entry['resolved'] ?? null) ? $entry['resolved'] : null,
                'integrity' => is_string($entry['integrity'] ?? null) ? $entry['integrity'] : null,
                'installScript' => (bool) ($entry['hasInstallScript'] ?? false),
            ]);
        }

        return self::sorted($packages);
    }

    /**
     * @param  array<mixed>  $dependencies
     * @param  list<LockedPackage>  $packages
     */
    private static function fromDependencies(array $dependencies, array &$packages, int $depth): void
    {
        foreach ($dependencies as $name => $entry) {
            if (! is_string($name) || ! is_array($entry) || ! is_string($entry['version'] ?? null)) {
                continue;
            }

            // Version 1 writes local and git dependencies as their source in "version".
            if (! str_starts_with($entry['version'], 'file:')) {
                $packages[] = new LockedPackage($name, $entry['version'], (bool) ($entry['dev'] ?? false), [
                    'depth' => $depth,
                    'resolved' => is_string($entry['resolved'] ?? null) ? $entry['resolved'] : null,
                    'integrity' => is_string($entry['integrity'] ?? null) ? $entry['integrity'] : null,
                    'installScript' => false,
                ]);
            }

            if (is_array($entry['dependencies'] ?? null)) {
                self::fromDependencies($entry['dependencies'], $packages, $depth + 1);
            }
        }
    }

    /**
     * @param  list<LockedPackage>  $packages
     * @return list<LockedPackage>
     */
    private static function sorted(array $packages): array
    {
        usort($packages, static fn (LockedPackage $a, LockedPackage $b): int => [$a->name, $a->extra['depth'] ?? 0, $a->version] <=> [$b->name, $b->extra['depth'] ?? 0, $b->version]);

        return $packages;
    }
}
