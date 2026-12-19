<?php

namespace Jtargosz\Wrapped\Security;

use Illuminate\Http\Client\Factory as HttpFactory;
use Jtargosz\Wrapped\Support\ApiCache;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Wrapped;
use Throwable;

/**
 * Packagist's security advisories (https://packagist.org/apidoc). Only
 * package names leave the machine: no versions, no project details.
 * Answers are kept for 24 hours; offline, any kept answer is used.
 */
final class PackagistAdvisories
{
    public const URL = 'https://packagist.org/api/security-advisories/';

    private const CHUNK = 100;

    private const TTL = 86400;

    private const CACHE = 'packagist-advisories';

    public function __construct(
        private HttpFactory $http,
        private ApiCache $cache,
        private Clock $clock,
        private float $timeout = 10.0,
    ) {}

    /**
     * @param  list<string>  $packages
     */
    public function lookup(array $packages, bool $offline = false): AdvisoryLookup
    {
        $packages = array_values(array_unique(array_map('strtolower', $packages)));
        sort($packages);

        $now = $this->clock->now()->getTimestamp();
        $cache = $this->cache->get(self::CACHE);
        $entries = is_array($cache['packages'] ?? null) ? $cache['packages'] : [];
        $missing = array_values(array_filter($packages, static fn (string $name): bool => ! is_array($entries[$name] ?? null)
            || $now - (int) ($entries[$name]['fetchedAt'] ?? 0) >= self::TTL));
        $error = null;
        $fetched = [];

        if (! $offline) {
            foreach (array_chunk($missing, self::CHUNK) as $chunk) {
                try {
                    foreach ($this->fetch($chunk) as $name => $entry) {
                        $entries[$name] = $entry + ['fetchedAt' => $now];
                        $fetched[$name] = true;
                    }
                } catch (Throwable $e) {
                    // The message can carry the URL and server details; the class is enough.
                    $error = 'Packagist could not be reached ('.class_basename($e).').';
                }
            }

            if ($fetched !== []) {
                $this->cache->put(self::CACHE, ['packages' => $entries]);
            }
        }

        $advisories = [];
        $unknown = [];
        $unchecked = [];
        $oldest = null;
        $fromCache = false;

        foreach ($packages as $name) {
            $entry = $entries[$name] ?? null;

            if (! is_array($entry)) {
                $unchecked[] = $name;

                continue;
            }

            $fromCache = $fromCache || ! isset($fetched[$name]);
            $oldest = $oldest === null ? (int) $entry['fetchedAt'] : min($oldest, (int) $entry['fetchedAt']);

            if (! ($entry['known'] ?? false)) {
                $unknown[] = $name;

                continue;
            }

            $advisories[$name] = array_map(static fn (array $data): Advisory => Advisory::fromArray($data), array_values(array_filter((array) ($entry['advisories'] ?? []), 'is_array')));
        }

        if ($offline && $unchecked !== []) {
            $error = 'Offline: Packagist was not asked.';
        }

        return new AdvisoryLookup(
            $advisories,
            $unknown,
            $unchecked,
            $oldest === null ? null : gmdate(DATE_ATOM, $oldest),
            $fromCache,
            $unchecked === [] ? null : $error,
        );
    }

    /**
     * @param  list<string>  $packages
     * @return array<string, array{known: bool, advisories: list<array<string, mixed>>}>
     */
    private function fetch(array $packages): array
    {
        $response = $this->http
            ->withUserAgent(Wrapped::PACKAGE.'/'.Wrapped::version().' (+'.Wrapped::REPOSITORY_URL.')')
            ->acceptJson()
            ->asForm()
            ->timeout((int) ceil($this->timeout))
            ->connectTimeout(5)
            ->post(self::URL, ['packages' => $packages])
            ->throw();

        $body = $response->json();
        $known = is_array($body) && is_array($body['advisories'] ?? null) ? $body['advisories'] : [];
        $lowercase = [];

        foreach ($known as $name => $list) {
            $lowercase[strtolower((string) $name)] = is_array($list) ? $list : [];
        }

        $entries = [];

        foreach ($packages as $name) {
            if (! array_key_exists($name, $lowercase)) {
                // Packagist leaves out the packages it has no data on.
                $entries[$name] = ['known' => false, 'advisories' => []];

                continue;
            }

            $advisories = [];

            foreach ($lowercase[$name] as $item) {
                $advisory = is_array($item) ? Advisory::fromPackagist($name, $item) : null;

                if ($advisory !== null) {
                    $advisories[] = $advisory->toArray();
                }
            }

            $entries[$name] = ['known' => true, 'advisories' => $advisories];
        }

        return $entries;
    }
}
