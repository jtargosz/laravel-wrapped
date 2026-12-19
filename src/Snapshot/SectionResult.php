<?php

namespace Jtargosz\Wrapped\Snapshot;

use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;
use Throwable;

final class SectionResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{code: string, level: string, message: string, hint: string|null}>  $notes
     */
    public function __construct(
        public readonly string $id,
        public readonly SectionStatus $status,
        public readonly array $data = [],
        public readonly array $notes = [],
        public readonly ?string $error = null,
        public readonly int $durationMs = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function ok(string $id, array $data, ?Notes $notes = null): self
    {
        return new self($id, SectionStatus::Ok, $data, $notes?->toArray() ?? []);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function partial(string $id, array $data, Notes $notes): self
    {
        return new self($id, SectionStatus::Partial, $data, $notes->toArray());
    }

    public static function skipped(string $id, Note $reason, ?Notes $notes = null): self
    {
        $notes ??= new Notes;
        $notes->add($reason);

        return new self($id, SectionStatus::Skipped, [], $notes->toArray());
    }

    public static function error(string $id, Throwable $exception, ?Notes $notes = null): self
    {
        $message = $exception->getMessage();
        $message = $message === '' ? get_class($exception) : get_class($exception).': '.$message;

        return new self($id, SectionStatus::Error, [], $notes?->toArray() ?? [], $message);
    }

    public function withDuration(int $milliseconds): self
    {
        return new self($this->id, $this->status, $this->data, $this->notes, $this->error, $milliseconds);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'durationMs' => $this->durationMs,
            'error' => $this->error,
            'notes' => $this->notes,
            'data' => $this->data,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $status = SectionStatus::tryFrom((string) ($data['status'] ?? ''));

        if (! is_string($data['id'] ?? null) || $status === null) {
            return null;
        }

        return new self(
            $data['id'],
            $status,
            is_array($data['data'] ?? null) ? $data['data'] : [],
            is_array($data['notes'] ?? null) ? array_values($data['notes']) : [],
            is_string($data['error'] ?? null) ? $data['error'] : null,
            (int) ($data['durationMs'] ?? 0),
        );
    }
}
