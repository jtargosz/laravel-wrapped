<?php

namespace Jtargosz\Wrapped\Git;

use RuntimeException;

/**
 * Reads many "revision:path" objects with one `git cat-file --batch`,
 * handing each one to a callback, so a year of 2 MB package-lock.json
 * versions never sits in memory at once.
 */
final class BlobReader
{
    public function __construct(private Git $git) {}

    /**
     * @param  list<string>  $names  e.g. "a1b2c3:composer.lock", paths from the repository root
     * @param  callable(string, string|null): void  $each  receives the name and the content, null when missing
     */
    public function each(RepositoryInfo $repository, array $names, callable $each, ?float $timeout = 600.0): void
    {
        $names = array_values(array_unique($names));

        if ($names === []) {
            return;
        }

        $process = $this->git->process($repository->directory, ['cat-file', '--batch'], $timeout);
        $process->setInput(implode("\n", $names)."\n");
        $process->start();

        $buffer = '';
        $index = 0;
        $expected = null;

        foreach ($process->getIterator($process::ITER_SKIP_ERR) as $chunk) {
            $process->clearOutput();
            $buffer .= $chunk;

            while ($index < count($names)) {
                if ($expected === null) {
                    $newline = strpos($buffer, "\n");

                    if ($newline === false) {
                        break;
                    }

                    $header = substr($buffer, 0, $newline);
                    $buffer = substr($buffer, $newline + 1);

                    if (str_ends_with($header, ' missing') || str_ends_with($header, ' ambiguous')) {
                        $each($names[$index++], null);

                        continue;
                    }

                    $parts = explode(' ', $header);
                    $expected = (int) end($parts);
                }

                // The content is followed by one newline.
                if (strlen($buffer) < $expected + 1) {
                    break;
                }

                $content = substr($buffer, 0, $expected);
                $buffer = substr($buffer, $expected + 1);
                $expected = null;
                $each($names[$index++], $content);
            }
        }

        $process->wait();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('git cat-file failed: '.trim($process->getErrorOutput()));
        }
    }

    /**
     * One object, or null when it does not exist.
     */
    public function read(RepositoryInfo $repository, string $name): ?string
    {
        $content = null;
        $this->each($repository, [$name], static function (string $name, ?string $blob) use (&$content): void {
            $content = $blob;
        });

        return $content;
    }
}
