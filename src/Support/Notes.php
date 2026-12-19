<?php

namespace Jtargosz\Wrapped\Support;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, Note>
 */
final class Notes implements Countable, IteratorAggregate
{
    /** @var list<Note> */
    private array $notes = [];

    public function add(Note $note): void
    {
        foreach ($this->notes as $existing) {
            if ($existing->code === $note->code && $existing->message === $note->message) {
                return;
            }
        }

        $this->notes[] = $note;
    }

    public function has(string $code): bool
    {
        foreach ($this->notes as $note) {
            if ($note->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Note>
     */
    public function all(): array
    {
        return $this->notes;
    }

    public function count(): int
    {
        return count($this->notes);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->notes);
    }

    /**
     * @return list<array{code: string, level: string, message: string, hint: string|null}>
     */
    public function toArray(): array
    {
        return array_map(static fn (Note $note): array => $note->toArray(), $this->notes);
    }
}
