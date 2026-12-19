<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * A package version written in a lock file.
 */
final class LockedPackage
{
    /**
     * @param  array<string, mixed>  $extra  ecosystem details, e.g. dist and source for Composer, integrity for npm
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly bool $dev = false,
        public readonly array $extra = [],
    ) {}

    /**
     * @return array{0: string, 1: string, 2: bool, 3: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [$this->name, $this->version, $this->dev, $this->extra];
    }

    /**
     * @param  array{0: string, 1: string, 2: bool, 3: array<string, mixed>}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data[0], $data[1], $data[2], $data[3]);
    }
}
