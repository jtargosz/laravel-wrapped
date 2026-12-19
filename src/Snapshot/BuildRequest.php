<?php

namespace Jtargosz\Wrapped\Snapshot;

use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Period\Period;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Wrapped;

/**
 * What to summarize. Its fingerprint decides whether a saved snapshot can
 * be reused: the same HEAD, period, tool version and config.
 */
final class BuildRequest
{
    /**
     * @param  array<string, mixed>  $config  config('wrapped')
     */
    public function __construct(
        public readonly Period $period,
        public readonly RepositoryInfo $repository,
        public readonly string $projectName,
        public readonly bool $external,
        public readonly Notes $notes,
        public readonly array $config = [],
        public readonly bool $offline = false,
        public readonly bool $database = true,
        public readonly ?string $connection = null,
        // A host given with --probe-tls, the only one Wrapped connects to on its own.
        public readonly ?string $probeTls = null,
    ) {}

    /**
     * "2026" for the app itself; another folder gets its own file.
     */
    public function key(): string
    {
        if (! $this->external) {
            return $this->period->key();
        }

        $folder = preg_replace('/[^a-z0-9]+/', '-', strtolower(basename(str_replace('\\', '/', $this->repository->directory)))) ?: 'repo';

        return $this->period->key().'-'.trim($folder, '-').'-'.substr(sha1($this->repository->directory), 0, 8);
    }

    public function fingerprint(): string
    {
        return sha1((string) json_encode([
            Snapshot::SCHEMA_VERSION,
            Wrapped::buildId(),
            $this->repository->head,
            $this->repository->prefix,
            $this->period->fromDate(),
            $this->period->toDate(),
            $this->offline,
            $this->database,
            $this->connection,
            $this->probeTls,
            $this->config,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(string $generatedAt, string $laravelVersion): array
    {
        return [
            'project' => $this->projectName,
            'period' => $this->period->toArray(),
            'repository' => $this->repository->toArray(),
            'external' => $this->external,
            'offline' => $this->offline,
            'generatedAt' => $generatedAt,
            'tool' => ['name' => Wrapped::PACKAGE, 'version' => Wrapped::version()],
            'laravel' => $laravelVersion,
            'php' => PHP_VERSION,
        ];
    }
}
