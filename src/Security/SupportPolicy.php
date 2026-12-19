<?php

namespace Jtargosz\Wrapped\Security;

/**
 * Security support dates of Laravel majors and PHP branches, from
 * resources/data/support-policy.php.
 */
final class SupportPolicy
{
    public const KNOWN = 'known';

    /** Older than every listed version: long out of support. */
    public const ENDED = 'ended';

    /** Newer than every listed version: this file needs an update. */
    public const UNKNOWN = 'unknown';

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(private array $data) {}

    public static function fromFile(?string $file = null): self
    {
        $data = require $file ?? __DIR__.'/../../resources/data/support-policy.php';

        return new self(is_array($data) ? $data : []);
    }

    public function verifiedAt(): string
    {
        return (string) ($this->data['verified_at'] ?? '');
    }

    /**
     * @return array{status: string, security: string|null, bugFixes: string|null}
     */
    public function laravel(int $major): array
    {
        return $this->find((array) ($this->data['laravel'] ?? []), (string) $major, 'bug_fixes');
    }

    /**
     * @param  string  $branch  "8.4"
     * @return array{status: string, security: string|null, bugFixes: string|null}
     */
    public function php(string $branch): array
    {
        return $this->find((array) ($this->data['php'] ?? []), $branch, 'active');
    }

    /**
     * "8.4" from "8.4.1", "^8.4", "8.4.*" or "v8.4"; null without a minor.
     */
    public static function phpBranch(?string $version): ?string
    {
        if ($version === null || preg_match('/(\d+)\.(\d+)/', $version, $match) !== 1) {
            return null;
        }

        return $match[1].'.'.$match[2];
    }

    /**
     * Whether security fixes still come out on $date (Y-m-d). Unknown
     * newer versions count as supported.
     *
     * @param  array{status: string, security: string|null, bugFixes: string|null}  $support
     */
    public static function supportedOn(array $support, string $date): bool
    {
        return match ($support['status']) {
            self::UNKNOWN => true,
            self::ENDED => false,
            default => $support['security'] !== null && $date <= $support['security'],
        };
    }

    /**
     * @param  array<int|string, mixed>  $versions
     * @return array{status: string, security: string|null, bugFixes: string|null}
     */
    private function find(array $versions, string $version, string $bugKey): array
    {
        foreach ($versions as $key => $dates) {
            if ((string) $key === $version && is_array($dates)) {
                return [
                    'status' => self::KNOWN,
                    'security' => is_string($dates['security'] ?? null) ? $dates['security'] : null,
                    'bugFixes' => is_string($dates[$bugKey] ?? null) ? $dates[$bugKey] : null,
                ];
            }
        }

        $keys = array_map('strval', array_keys($versions));
        $older = $keys !== [] && version_compare($version, $keys[0], '<');

        return ['status' => $older ? self::ENDED : self::UNKNOWN, 'security' => null, 'bugFixes' => null];
    }
}
