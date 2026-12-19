<?php

namespace Jtargosz\Wrapped\Security;

/**
 * A published vulnerability of one package. Composer advisories carry a
 * version constraint; OSV entries (npm) list the affected versions.
 */
final class Advisory
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    /**
     * @param  string|null  $published  Y-m-d
     * @param  string  $affected  a Composer constraint such as ">=13.0.0,<13.46.0|<12.77.0"
     * @param  list<string>  $versions  affected versions listed one by one (OSV)
     */
    public function __construct(
        public readonly string $id,
        public readonly string $package,
        public readonly string $title,
        public readonly ?string $published,
        public readonly ?string $severity = null,
        public readonly ?string $cve = null,
        public readonly ?string $ghsa = null,
        public readonly ?string $link = null,
        public readonly string $affected = '',
        public readonly array $versions = [],
        public readonly bool $malicious = false,
    ) {}

    /**
     * An entry of Packagist's security-advisories API.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function fromPackagist(string $package, array $entry): ?self
    {
        $id = $entry['advisoryId'] ?? null;
        $affected = $entry['affectedVersions'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($affected)) {
            return null;
        }

        $ghsa = null;

        foreach ((array) ($entry['sources'] ?? []) as $source) {
            $remote = is_array($source) ? ($source['remoteId'] ?? null) : null;

            if (is_string($remote) && str_starts_with($remote, 'GHSA-')) {
                $ghsa = $remote;
            }
        }

        $reported = is_string($entry['reportedAt'] ?? null) ? $entry['reportedAt'] : '';

        return new self(
            $id,
            strtolower($package),
            is_string($entry['title'] ?? null) ? $entry['title'] : $id,
            preg_match('/^\d{4}-\d{2}-\d{2}/', $reported, $match) === 1 ? $match[0] : null,
            self::severity($entry['severity'] ?? null),
            is_string($entry['cve'] ?? null) && $entry['cve'] !== '' ? $entry['cve'] : null,
            $ghsa,
            is_string($entry['link'] ?? null) && $entry['link'] !== '' ? $entry['link'] : null,
            $affected,
        );
    }

    /**
     * An OSV.dev entry (as OsvClient::compact() keeps it). Its SEMVER
     * ranges become a Composer-style constraint, so the fixed version is
     * found the same way for npm as for Composer. MAL- entries are
     * malicious packages and count as critical.
     *
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $versions  the versions OSV.dev said are affected
     */
    public static function fromOsv(array $entry, string $package, array $versions): self
    {
        $id = (string) ($entry['id'] ?? '');
        $aliases = array_values(array_filter((array) ($entry['aliases'] ?? []), 'is_string'));
        $cve = null;
        $ghsa = str_starts_with($id, 'GHSA-') ? $id : null;

        foreach ($aliases as $alias) {
            $cve ??= str_starts_with($alias, 'CVE-') ? $alias : null;
            $ghsa ??= str_starts_with($alias, 'GHSA-') ? $alias : null;
        }

        $ranges = [];

        foreach ((array) ($entry['affected'] ?? []) as $affected) {
            if (! is_array($affected) || ($affected['name'] ?? null) !== $package) {
                continue;
            }

            foreach ((array) ($affected['ranges'] ?? []) as $range) {
                if (is_array($range) && ($range['type'] ?? null) === 'SEMVER') {
                    $ranges = [...$ranges, ...self::semverRanges((array) ($range['events'] ?? []))];
                }
            }
        }

        $published = is_string($entry['published'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}/', $entry['published'], $match) === 1 ? $match[0] : null;
        $malicious = str_starts_with($id, 'MAL-');

        return new self(
            $id,
            $package,
            is_string($entry['summary'] ?? null) && $entry['summary'] !== '' ? $entry['summary'] : $id,
            $published,
            $malicious ? 'critical' : self::severity($entry['severity'] ?? null),
            $cve,
            $ghsa,
            'https://osv.dev/vulnerability/'.rawurlencode($id),
            implode('|', $ranges),
            array_values(array_unique($versions)),
            $malicious,
        );
    }

    /**
     * OSV events in order ("introduced", "fixed", "last_affected") as
     * ranges: introduced 1.0.0 + fixed 1.0.5 is ">=1.0.0,<1.0.5".
     *
     * @param  array<mixed>  $events
     * @return list<string>
     */
    private static function semverRanges(array $events): array
    {
        $ranges = [];
        $start = null;

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            if (is_string($event['introduced'] ?? null)) {
                $start = $event['introduced'];
            } elseif ($start !== null && is_string($event['fixed'] ?? null)) {
                $ranges[] = ($start === '0' ? '' : '>='.$start.',').'<'.$event['fixed'];
                $start = null;
            } elseif ($start !== null && is_string($event['last_affected'] ?? null)) {
                $ranges[] = ($start === '0' ? '' : '>='.$start.',').'<='.$event['last_affected'];
                $start = null;
            }
        }

        if ($start !== null) {
            $ranges[] = '>='.$start;
        }

        return array_map(static fn (string $range): string => ltrim($range, ','), $ranges);
    }

    /**
     * "critical", "high", "medium" or "low"; "moderate" (GitHub, OSV) is medium.
     */
    public static function severity(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));
        $value = $value === 'moderate' ? 'medium' : $value;

        return in_array($value, self::SEVERITIES, true) ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'package' => $this->package,
            'title' => $this->title,
            'published' => $this->published,
            'severity' => $this->severity,
            'cve' => $this->cve,
            'ghsa' => $this->ghsa,
            'link' => $this->link,
            'affected' => $this->affected,
            'versions' => $this->versions,
            'malicious' => $this->malicious,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['package'] ?? ''),
            (string) ($data['title'] ?? ''),
            is_string($data['published'] ?? null) ? $data['published'] : null,
            self::severity($data['severity'] ?? null),
            is_string($data['cve'] ?? null) ? $data['cve'] : null,
            is_string($data['ghsa'] ?? null) ? $data['ghsa'] : null,
            is_string($data['link'] ?? null) ? $data['link'] : null,
            (string) ($data['affected'] ?? ''),
            array_values(array_map('strval', (array) ($data['versions'] ?? []))),
            (bool) ($data['malicious'] ?? false),
        );
    }
}
