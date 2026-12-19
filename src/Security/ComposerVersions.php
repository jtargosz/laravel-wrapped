<?php

namespace Jtargosz\Wrapped\Security;

use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Throwable;

/**
 * Lock file versions against advisory constraints, with composer/semver,
 * the library Composer itself uses.
 */
final class ComposerVersions
{
    /**
     * The version to compare, or null for a branch ("dev-main", "2.x-dev"):
     * a branch has no fixed code, so a constraint says nothing about it.
     */
    public static function comparable(string $version): ?string
    {
        $version = trim($version);

        if ($version === '' || str_starts_with(strtolower($version), 'dev-')) {
            return null;
        }

        try {
            $normalized = (new VersionParser)->normalize($version);
        } catch (Throwable) {
            return null;
        }

        return str_ends_with($normalized, '-dev') ? null : $version;
    }

    /**
     * Whether $version is in $constraint, e.g. 13.45.0 in ">=13.0.0,<13.46.0|<12.77.0".
     * A constraint Composer cannot read affects nothing.
     */
    public static function affects(string $constraint, string $version): bool
    {
        $version = self::comparable($version);

        if ($version === null || trim($constraint) === '') {
            return false;
        }

        try {
            return Semver::satisfies($version, $constraint);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The first version outside the range $version is in: "13.46.0" for
     * 13.45.0 and ">=13.0.0,<13.46.0|<12.77.0". Null when the range has no
     * upper bound (every later version is affected) or "<=" is used.
     */
    public static function fixedIn(string $constraint, string $version): ?string
    {
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $range) {
            if ($range === '' || ! self::affects($range, $version)) {
                continue;
            }

            if (preg_match('/<(?!=)\s*v?(\d[\w.\-]*)/', $range, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * The highest of $versions, or null for none.
     *
     * @param  list<string>  $versions
     */
    public static function highest(array $versions): ?string
    {
        $highest = null;

        foreach ($versions as $version) {
            try {
                if ($highest === null || Comparator::greaterThan($version, $highest)) {
                    $highest = $version;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $highest;
    }
}
