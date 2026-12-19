<?php

namespace Jtargosz\Wrapped\Snapshot;

use JsonException;
use RuntimeException;

/**
 * Snapshots live in storage/app/wrapped, which gets its own .gitignore:
 * they describe the team's year and must not be committed by accident.
 */
final class SnapshotStore
{
    public function __construct(private string $directory) {}

    public function directory(): string
    {
        return $this->directory;
    }

    public function path(string $key): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$key.'.json';
    }

    public function load(string $key): ?Snapshot
    {
        $path = $this->path($key);

        if (! is_file($path)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? Snapshot::fromArray($data) : null;
    }

    public function save(Snapshot $snapshot): string
    {
        $this->prepare();

        $path = $this->path($snapshot->key);
        $json = json_encode(
            $snapshot->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        // Write next to the target and rename, so a reader never sees half a file.
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (@file_put_contents($temporary, $json."\n") === false || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Could not write the snapshot to %s.', $path));
        }

        return $path;
    }

    private function prepare(): void
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0775, true) && ! is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Could not create %s.', $this->directory));
        }

        $ignore = $this->directory.DIRECTORY_SEPARATOR.'.gitignore';

        if (! is_file($ignore)) {
            @file_put_contents($ignore, "*\n");
        }
    }
}
