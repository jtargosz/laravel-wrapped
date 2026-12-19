<?php

namespace Jtargosz\Wrapped\Code;

use Jtargosz\Wrapped\Git\BlobReader;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use RuntimeException;

/**
 * The files of one revision and their contents, read from Git. Contents
 * are kept by blob id, so a file that did not change between two
 * revisions is read once.
 */
final class RevisionTree
{
    /** @var array<string, string> blob => contents */
    private array $contents = [];

    public function __construct(
        private Git $git,
        private BlobReader $blobs,
    ) {}

    /**
     * Paths relative to the app folder => blob ids, for files up to $maxSize bytes.
     *
     * @return array<string, string>
     */
    public function files(RepositoryInfo $repository, string $revision, int $maxSize = CodeIndex::MAX_FILE_SIZE): array
    {
        // The whole tree with full names, then the app folder of a monorepo.
        $result = $this->git->run($repository->directory, ['ls-tree', '-r', '-z', '-l', '--full-tree', $revision]);

        if (! $result->successful()) {
            throw new RuntimeException('git ls-tree failed: '.$result->firstErrorLine());
        }

        $files = [];

        foreach (explode("\0", $result->output) as $entry) {
            if (preg_match('/^\d+ blob ([0-9a-f]+) +(\d+)\t(.+)$/s', $entry, $match) !== 1 || (int) $match[2] > $maxSize) {
                continue;
            }

            $path = $match[3];

            if ($repository->prefix !== '') {
                if (! str_starts_with($path, $repository->prefix)) {
                    continue;
                }

                $path = substr($path, strlen($repository->prefix));
            }

            $files[$path] = $match[1];
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param  array<string, string>  $files  path => blob
     * @return array<string, string> path => contents
     */
    public function read(RepositoryInfo $repository, array $files): array
    {
        $missing = array_values(array_unique(array_filter($files, fn (string $blob): bool => ! isset($this->contents[$blob]))));

        if ($missing !== []) {
            $this->blobs->each($repository, $missing, function (string $blob, ?string $content): void {
                if ($content !== null) {
                    $this->contents[$blob] = $content;
                }
            });
        }

        $result = [];

        foreach ($files as $path => $blob) {
            if (isset($this->contents[$blob])) {
                $result[(string) $path] = $this->contents[$blob];
            }
        }

        return $result;
    }
}
