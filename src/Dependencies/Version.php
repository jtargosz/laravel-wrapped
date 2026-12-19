<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * Version strings from lock files, Composer ("v13.46.0") and npm ("4.1.2").
 */
final class Version
{
    /**
     * The major number, or null for branches such as "dev-main".
     */
    public static function major(string $version): ?int
    {
        if (preg_match('/^v?(\d+)(?:\.|$)/i', trim($version), $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * "v13.46.0" reads as "13.46.0".
     */
    public static function pretty(string $version): string
    {
        $version = trim($version);

        return preg_match('/^v\d/i', $version) === 1 ? substr($version, 1) : $version;
    }

    /**
     * A new major version, with 0.x treated as semver does: 0.3 to 0.4 breaks too.
     */
    public static function isMajorUpgrade(string $from, string $to): bool
    {
        $a = self::parts($from);
        $b = self::parts($to);

        if ($a === null || $b === null) {
            return false;
        }

        if ($a[0] === 0 && $b[0] === 0) {
            return $b[1] > $a[1];
        }

        return $b[0] > $a[0];
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private static function parts(string $version): ?array
    {
        if (preg_match('/^v?(\d+)(?:\.(\d+))?/i', trim($version), $match) !== 1) {
            return null;
        }

        return [(int) $match[1], (int) ($match[2] ?? 0)];
    }
}
