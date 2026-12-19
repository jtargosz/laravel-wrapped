<?php

namespace Jtargosz\Wrapped\Security;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Jtargosz\Wrapped\Support\ApiCache;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Wrapped;
use Throwable;

/**
 * OSV.dev (https://google.github.io/osv.dev/api/): which package versions
 * have known vulnerabilities or are malicious. Only package names and
 * versions leave the machine.
 *
 * - /v1/querybatch answers with ids only, at most 500 queries at a time.
 *   A 400 means one query is bad, so the batch is split in half until the
 *   bad one is found. A result with next_page_token is asked again.
 * - /v1/vulns/{id} gives the details, eight at a time.
 * - Answers are kept for 24 hours and details until OSV changes them;
 *   offline, whatever is kept is used. Withdrawn entries are left out.
 */
final class OsvClient
{
    public const BATCH_URL = 'https://api.osv.dev/v1/querybatch';

    public const VULN_URL = 'https://api.osv.dev/v1/vulns/';

    private const BATCH = 500;

    private const POOL = 8;

    private const TTL = 86400;

    private const MAX_PAGES = 20;

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private HttpFactory $http,
        private ApiCache $cache,
        private Clock $clock,
        private float $timeout = 10.0,
    ) {}

    /**
     * @param  array<string, list<string>>  $packages  name => versions
     */
    public function lookup(array $packages, string $ecosystem = 'npm', bool $offline = false): AdvisoryLookup
    {
        $this->errors = [];
        $now = $this->clock->now()->getTimestamp();
        $queryCache = 'osv-queries-'.$ecosystem;
        $saved = $this->cache->get($queryCache);
        $answers = is_array($saved['pairs'] ?? null) ? $saved['pairs'] : [];
        $pairs = [];

        foreach ($packages as $name => $versions) {
            foreach (array_unique($versions) as $version) {
                $pairs[$name.'@'.$version] = [(string) $name, (string) $version];
            }
        }

        ksort($pairs);
        $stale = array_filter($pairs, static fn (array $pair, string $key): bool => ! is_array($answers[$key] ?? null)
            || $now - (int) ($answers[$key]['fetchedAt'] ?? 0) >= self::TTL, ARRAY_FILTER_USE_BOTH);
        $modified = [];
        $fetched = [];

        if (! $offline && $stale !== []) {
            foreach (array_chunk($stale, self::BATCH, true) as $chunk) {
                foreach ($this->batch($chunk, $ecosystem) as $key => $vulns) {
                    $answers[$key] = ['ids' => array_values(array_unique(array_column($vulns, 'id'))), 'fetchedAt' => $now];
                    $fetched[$key] = true;

                    foreach ($vulns as $vuln) {
                        $modified[$vuln['id']] = $vuln['modified'];
                    }
                }
            }

            if ($fetched !== []) {
                $this->cache->put($queryCache, ['pairs' => $answers]);
            }
        }

        $details = $this->details($pairs, $answers, $modified, $offline);
        $affected = [];
        $unchecked = [];
        $oldest = null;
        $fromCache = false;

        foreach ($pairs as $key => [$name, $version]) {
            $answer = $answers[$key] ?? null;

            if (! is_array($answer)) {
                $unchecked[] = $key;

                continue;
            }

            $fromCache = $fromCache || ! isset($fetched[$key]);
            $oldest = $oldest === null ? (int) $answer['fetchedAt'] : min($oldest, (int) $answer['fetchedAt']);

            foreach ((array) ($answer['ids'] ?? []) as $id) {
                $entry = $details[$id] ?? ['id' => $id];

                if (($entry['withdrawn'] ?? null) !== null) {
                    continue;
                }

                $affected[$name][(string) $id]['entry'] = $entry;
                $affected[$name][(string) $id]['versions'][] = $version;
            }
        }

        $advisories = [];

        foreach ($affected as $name => $byId) {
            foreach ($byId as $item) {
                $advisories[$name][] = Advisory::fromOsv($item['entry'], $name, $item['versions']);
            }
        }

        if ($offline && $unchecked !== []) {
            $this->errors[] = 'Offline: OSV.dev was not asked.';
        }

        return new AdvisoryLookup(
            $advisories,
            [],
            $unchecked,
            $oldest === null ? null : gmdate(DATE_ATOM, $oldest),
            $fromCache,
            $this->errors === [] ? null : implode(' ', array_values(array_unique($this->errors))),
        );
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $pairs  key => [name, version]
     * @return array<string, list<array{id: string, modified: string}>> the answered keys
     */
    private function batch(array $pairs, string $ecosystem): array
    {
        $answered = [];
        $pending = array_map(static fn (array $pair): array => ['pair' => $pair, 'token' => null], $pairs);

        for ($page = 0; $pending !== [] && $page < self::MAX_PAGES; $page++) {
            $queries = [];

            foreach ($pending as $item) {
                $query = ['package' => ['ecosystem' => $ecosystem, 'name' => $item['pair'][0]], 'version' => $item['pair'][1]];

                if ($item['token'] !== null) {
                    $query['page_token'] = $item['token'];
                }

                $queries[] = $query;
            }

            try {
                $response = $this->client()->asJson()->post(self::BATCH_URL, ['queries' => $queries]);
            } catch (Throwable $e) {
                // The message can carry the URL and server details; the class is enough.
                $this->errors[] = 'OSV.dev could not be reached ('.class_basename($e).').';

                return $answered;
            }

            if ($response->status() === 400) {
                if (count($pending) === 1) {
                    $this->errors[] = 'OSV.dev did not accept the query for '.array_key_first($pending).'.';

                    return $answered;
                }

                // One bad query fails the batch: ask the halves on their own.
                $half = (int) ceil(count($pending) / 2);
                $keys = array_keys($pending);

                foreach ([array_slice($keys, 0, $half), array_slice($keys, $half)] as $part) {
                    $subset = array_intersect_key($pairs, array_flip($part));

                    foreach ($this->batch($subset, $ecosystem) as $key => $vulns) {
                        $answered[$key] = [...($answered[$key] ?? []), ...$vulns];
                    }
                }

                return $answered;
            }

            if (! $response->successful()) {
                $this->errors[] = 'OSV.dev answered '.$response->status().'.';

                return $answered;
            }

            $results = (array) ($response->json('results') ?? []);
            $next = [];

            foreach (array_keys($pending) as $index => $key) {
                $result = is_array($results[$index] ?? null) ? $results[$index] : null;

                if ($result === null) {
                    continue;
                }

                $vulns = [];

                foreach ((array) ($result['vulns'] ?? []) as $vuln) {
                    if (is_array($vuln) && is_string($vuln['id'] ?? null)) {
                        $vulns[] = ['id' => $vuln['id'], 'modified' => is_string($vuln['modified'] ?? null) ? $vuln['modified'] : ''];
                    }
                }

                $answered[$key] = [...($answered[$key] ?? []), ...$vulns];

                if (is_string($result['next_page_token'] ?? null) && $result['next_page_token'] !== '') {
                    $next[$key] = ['pair' => $pending[$key]['pair'], 'token' => $result['next_page_token']];
                }
            }

            $pending = $next;
        }

        // A query that still had pages after the limit stays unchecked.
        foreach (array_keys($pending) as $key) {
            unset($answered[$key]);
            $this->errors[] = 'OSV.dev had too many pages for '.$key.'.';
        }

        return $answered;
    }

    /**
     * The details of every id the pairs got, from the cache or OSV.dev.
     *
     * @param  array<string, array{0: string, 1: string}>  $pairs
     * @param  array<string, mixed>  $answers
     * @param  array<string, string>  $modified  id => modified, from this run's batches
     * @return array<string, array<string, mixed>>
     */
    private function details(array $pairs, array $answers, array $modified, bool $offline): array
    {
        $saved = $this->cache->get('osv-vulns');
        $vulns = is_array($saved['vulns'] ?? null) ? $saved['vulns'] : [];
        $ids = [];

        foreach (array_keys($pairs) as $key) {
            foreach ((array) ($answers[$key]['ids'] ?? []) as $id) {
                $ids[(string) $id] = true;
            }
        }

        $missing = array_values(array_filter(array_keys($ids), static fn (string $id): bool => ! is_array($vulns[$id] ?? null)
            || (isset($modified[$id]) && ($vulns[$id]['modified'] ?? null) !== $modified[$id])));
        $changed = false;
        $failed = 0;

        if (! $offline) {
            foreach (array_chunk($missing, self::POOL) as $group) {
                try {
                    $responses = $this->http->pool(fn (Pool $pool): array => array_map(
                        fn (string $id) => $this->client($pool->as($id))->get(self::VULN_URL.rawurlencode($id)),
                        $group
                    ));
                } catch (Throwable) {
                    $responses = [];
                }

                foreach ($group as $id) {
                    $response = $responses[$id] ?? null;
                    $data = $response instanceof Response && $response->successful() ? $response->json() : null;

                    if (! is_array($data) || ($data['id'] ?? null) !== $id) {
                        $failed++;

                        continue;
                    }

                    $vulns[$id] = self::compact($data);
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $this->cache->put('osv-vulns', ['vulns' => $vulns]);
        }

        if ($failed > 0) {
            $this->errors[] = sprintf('OSV.dev did not send the details of %d %s.', $failed, $failed === 1 ? 'entry' : 'entries');
        }

        return array_intersect_key($vulns, $ids);
    }

    /**
     * The fields Wrapped uses; affected versions lists can be long, so
     * only the ranges are kept.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function compact(array $data): array
    {
        $affected = [];

        foreach ((array) ($data['affected'] ?? []) as $item) {
            if (! is_array($item) || ! is_string($item['package']['name'] ?? null)) {
                continue;
            }

            $affected[] = [
                'name' => $item['package']['name'],
                'ranges' => array_values(array_filter((array) ($item['ranges'] ?? []), 'is_array')),
            ];
        }

        return [
            'id' => (string) $data['id'],
            'modified' => is_string($data['modified'] ?? null) ? $data['modified'] : null,
            'summary' => is_string($data['summary'] ?? null) ? $data['summary'] : null,
            'published' => is_string($data['published'] ?? null) ? $data['published'] : null,
            'withdrawn' => is_string($data['withdrawn'] ?? null) && $data['withdrawn'] !== '' ? $data['withdrawn'] : null,
            'aliases' => array_values(array_filter((array) ($data['aliases'] ?? []), 'is_string')),
            'severity' => is_string($data['database_specific']['severity'] ?? null) ? $data['database_specific']['severity'] : null,
            'affected' => $affected,
        ];
    }

    private function client(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? $this->http->acceptJson())
            ->withUserAgent(Wrapped::PACKAGE.'/'.Wrapped::version().' (+'.Wrapped::REPOSITORY_URL.')')
            ->acceptJson()
            ->timeout((int) ceil($this->timeout))
            ->connectTimeout(5);
    }
}
