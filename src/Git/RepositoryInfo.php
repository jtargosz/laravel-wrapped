<?php

namespace Jtargosz\Wrapped\Git;

/**
 * What git knows about the folder Wrapped summarizes.
 */
final class RepositoryInfo
{
    /**
     * @param  string  $directory  the folder of the app (the --path or the app's base path)
     * @param  string|null  $root  the top of the work tree, as git prints it
     * @param  string  $prefix  the app folder inside the repository, "" or "apps/api/"
     */
    public function __construct(
        public readonly RepositoryState $state,
        public readonly string $directory,
        public readonly ?string $root = null,
        public readonly string $prefix = '',
        public readonly ?string $head = null,
        public readonly ?string $branch = null,
        public readonly bool $shallow = false,
        public readonly ?string $error = null,
    ) {}

    /**
     * True when there are commits to read.
     */
    public function hasHistory(): bool
    {
        return $this->state === RepositoryState::Ready;
    }

    public function shortHead(): ?string
    {
        return $this->head !== null ? substr($this->head, 0, 7) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state->value,
            'root' => $this->root,
            'prefix' => $this->prefix,
            'head' => $this->head,
            'branch' => $this->branch,
            'shallow' => $this->shallow,
        ];
    }
}
