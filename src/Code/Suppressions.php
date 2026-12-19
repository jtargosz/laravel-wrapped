<?php

namespace Jtargosz\Wrapped\Code;

use Closure;

/**
 * Comments that silence one issue (copied from laravel-scorecard, which
 * reads `scorecard-ignore`; Wrapped reads that and `wrapped-ignore`):
 *
 *     DB::raw($sql); // wrapped-ignore sql-injection-raw: built from constants
 *
 *     // wrapped-ignore sql-injection-raw: built from constants
 *     DB::raw($sql);
 *
 *     {{-- scorecard-ignore blade-unescaped-output: sanitized when saved --}}
 *
 * The reason after the colon is required. A comment without it does not
 * silence anything and is reported as a note.
 */
final class Suppressions
{
    private const PATTERN = '~(?://|#|/\*|\{\{--)\s*(wrapped|scorecard)-ignore\s+([a-z0-9-]+(?:\s*,\s*[a-z0-9-]+)*)(.*)$~i';

    /** @var array<string, list<string>|null> */
    private array $files = [];

    /** @var array<string, true> */
    private array $reported = [];

    /**
     * @param  Closure(string): ?string  $contents  a file's contents by its path, null when unknown
     * @param  (Closure(string): void)|null  $note
     */
    public function __construct(
        private Closure $contents,
        private ?Closure $note = null,
    ) {}

    public static function forIndex(CodeIndex $code, ?Closure $note = null): self
    {
        return new self(static fn (string $path): ?string => $code->contents($path), $note);
    }

    /**
     * The reason an issue at this line is silenced, or null.
     */
    public function reasonFor(string $checkId, string $file, int $line): ?string
    {
        $lines = $this->lines($file);

        if ($lines === null) {
            return null;
        }

        foreach ([$line, $line - 1] as $number) {
            $parsed = self::parse($lines[$number - 1] ?? '');

            if ($parsed === null || ! in_array($checkId, $parsed['ids'], true)) {
                continue;
            }

            if ($parsed['reason'] !== '') {
                return $parsed['reason'];
            }

            $this->noteOnce(sprintf(
                '%s:%d: %s-ignore %s has no reason, so it does not silence anything. Add one after a colon.',
                $file,
                $number,
                $parsed['tool'],
                $checkId
            ));
        }

        return null;
    }

    /**
     * @return array{ids: list<string>, reason: string, tool: string}|null
     */
    public static function parse(string $line): ?array
    {
        if (preg_match(self::PATTERN, $line, $match) !== 1) {
            return null;
        }

        $ids = array_map('trim', explode(',', strtolower($match[2])));
        $rest = (string) preg_replace('~\s*(\*/|--\}\})\s*$~', '', trim($match[3]));
        $reason = str_starts_with($rest, ':') ? trim(substr($rest, 1)) : '';

        return ['ids' => $ids, 'reason' => $reason, 'tool' => strtolower($match[1])];
    }

    /**
     * @return list<string>|null
     */
    private function lines(string $file): ?array
    {
        if (! array_key_exists($file, $this->files)) {
            $contents = ($this->contents)($file);
            $this->files[$file] = $contents === null ? null : explode("\n", SourceFile::normalize($contents));
        }

        return $this->files[$file];
    }

    private function noteOnce(string $message): void
    {
        if ($this->note !== null && ! isset($this->reported[$message])) {
            $this->reported[$message] = true;
            ($this->note)($message);
        }
    }
}
