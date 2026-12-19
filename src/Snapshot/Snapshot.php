<?php

namespace Jtargosz\Wrapped\Snapshot;

/**
 * Everything Wrapped read for one period, saved as JSON so the page, the
 * cards and the agent report do not read the history again.
 */
final class Snapshot
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param  array<string, mixed>  $meta  project, period, repository, tool version, build time
     * @param  array<string, SectionResult>  $sections
     * @param  list<array{code: string, level: string, message: string, hint: string|null}>  $notes
     */
    public function __construct(
        public readonly string $key,
        public readonly string $fingerprint,
        public readonly array $meta,
        private array $sections = [],
        private array $notes = [],
    ) {}

    public function withSection(SectionResult $result): self
    {
        $sections = $this->sections;
        $sections[$result->id] = $result;

        return new self($this->key, $this->fingerprint, $this->meta, $sections, $this->notes);
    }

    public function section(string $id): ?SectionResult
    {
        return $this->sections[$id] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(string $id): array
    {
        return $this->section($id)->data ?? [];
    }

    /**
     * @return array<string, SectionResult>
     */
    public function sections(): array
    {
        return $this->sections;
    }

    /**
     * Notes about the whole run, e.g. a shallow clone.
     *
     * @return list<array{code: string, level: string, message: string, hint: string|null}>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'key' => $this->key,
            'fingerprint' => $this->fingerprint,
            'meta' => $this->meta,
            'notes' => $this->notes,
            'sections' => array_map(static fn (SectionResult $result): array => $result->toArray(), $this->sections),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (($data['schemaVersion'] ?? null) !== self::SCHEMA_VERSION
            || ! is_string($data['key'] ?? null)
            || ! is_string($data['fingerprint'] ?? null)) {
            return null;
        }

        $sections = [];

        foreach (is_array($data['sections'] ?? null) ? $data['sections'] : [] as $section) {
            $result = is_array($section) ? SectionResult::fromArray($section) : null;

            if ($result !== null) {
                $sections[$result->id] = $result;
            }
        }

        return new self(
            $data['key'],
            $data['fingerprint'],
            is_array($data['meta'] ?? null) ? $data['meta'] : [],
            $sections,
            is_array($data['notes'] ?? null) ? array_values($data['notes']) : [],
        );
    }
}
