<?php

namespace Jtargosz\Wrapped\Secrets;

use Jtargosz\Wrapped\Support\PathPattern;

/**
 * The rules of resources/data/secret-rules.php and sensitive-files.php.
 *
 * A match never leaves this class with its value: callers get the rule
 * and a fingerprint, the first 16 hex characters of SHA-256 over the rule
 * and the value. The same secret in history and at HEAD has the same
 * fingerprint, and the fingerprint can be put in ignore_fingerprints.
 */
final class SecretRules
{
    /** Lines this long are minified code or data, not configuration. */
    public const MAX_LINE = 4000;

    /** Comments that mark a line as a known, accepted value. */
    private const ALLOW = ['gitleaks:allow', 'wrapped-ignore'];

    /**
     * @param  array<string, array<string, mixed>>  $rules
     * @param  list<string>  $placeholders
     * @param  array<string, array<string, mixed>>  $files
     * @param  list<string>  $skip
     */
    /**
     * One regex of every rule's keywords. A line without any of them has
     * no secret, and most lines of a diff have none, so one match replaces
     * a loop over every rule.
     */
    private string $keywords;

    public function __construct(
        private array $rules,
        private array $placeholders,
        private array $files,
        private array $skip,
    ) {
        $keywords = [];

        foreach ($this->rules as $rule) {
            foreach ((array) ($rule['keywords'] ?? []) as $keyword) {
                $keywords[] = preg_quote(strtolower((string) $keyword), '/');
            }
        }

        // A rule needs a keyword to match at all (see hasKeyword()).
        $this->keywords = $keywords === [] ? '/(?!)/' : '/'.implode('|', array_unique($keywords)).'/i';
    }

    public static function fromFiles(): self
    {
        $secrets = require __DIR__.'/../../resources/data/secret-rules.php';
        $files = require __DIR__.'/../../resources/data/sensitive-files.php';

        return new self(
            (array) ($secrets['rules'] ?? []),
            array_values((array) ($secrets['placeholders'] ?? [])),
            (array) ($files['files'] ?? []),
            array_values((array) ($files['skip'] ?? [])),
        );
    }

    public function name(string $rule): string
    {
        return (string) ($this->rules[$rule]['name'] ?? $this->files[$rule]['name'] ?? $rule);
    }

    /**
     * Whether a path is left out of the scan: built or vendored code.
     *
     * @param  list<string>  $exclude  more patterns from the config
     */
    /**
     * The built-in skip list as Git pathspecs, so `git log -p` does not
     * write diffs that would be skipped anyway (lock files alone are a
     * sixth of a year of Firefly III). {@see skips()} still decides.
     *
     * @return list<string>
     */
    public function excludePathspecs(): array
    {
        return array_map(static fn (string $pattern): string => ':(exclude,glob)'.$pattern, $this->skip);
    }

    public function skips(string $path, array $exclude = []): bool
    {
        return PathPattern::matchesAny([...$this->skip, ...$exclude], $path);
    }

    /**
     * The secrets on one line of $path, as [rule, fingerprint] pairs. A
     * private key's value is on the next line, so it comes back as
     * [rule, null]: call {@see multiline()} with that line.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    public function line(string $path, string $line): array
    {
        if ($line === '' || strlen($line) > self::MAX_LINE || preg_match($this->keywords, $line) !== 1) {
            return [];
        }

        $lower = strtolower($line);

        foreach (self::ALLOW as $marker) {
            if (str_contains($lower, $marker)) {
                return [];
            }
        }

        $found = [];

        foreach ($this->rules as $id => $rule) {
            if (! $this->hasKeyword($lower, (array) ($rule['keywords'] ?? []))) {
                continue;
            }

            if ((isset($rule['files']) && ! PathPattern::matchesAny((array) $rule['files'], $path))
                || (isset($rule['skip_files']) && PathPattern::matchesAny((array) $rule['skip_files'], $path))) {
                continue;
            }

            if (preg_match_all((string) $rule['regex'], $line, $matches, PREG_SET_ORDER) === false) {
                continue;
            }

            foreach ($matches as $match) {
                if ($rule['multiline'] ?? false) {
                    $found[] = [(string) $id, null];

                    continue;
                }

                $value = $match[1] ?? $match[0];

                if ($value !== '' && $this->real($value, (float) ($rule['entropy'] ?? 0))) {
                    $found[] = [(string) $id, self::fingerprint((string) $id, $value)];
                }
            }
        }

        return $found;
    }

    /**
     * The fingerprint of a private key from the first line of its body.
     */
    public function multiline(string $rule, string $nextLine): ?string
    {
        // The body may sit in a string literal: 'MIIE...', "MIIE...\n",
        $body = (string) preg_replace('/^[\s\'"]+|(?:\\\\n|[\s\'",.;])+$/', '', $nextLine);

        // A key body is base64. A header such as "Proc-Type:", an empty body, or
        // code after a PEM header in a check such as str_contains($pem,
        // '-----BEGIN PRIVATE KEY-----') is not a key.
        if (preg_match('#^[A-Za-z0-9+/]{16,}={0,2}$#', $body) !== 1) {
            return null;
        }

        return self::fingerprint($rule, $body);
    }

    /**
     * The sensitive-file rule $path falls under, or null. $content is
     * what is known of the file: all of it at HEAD, its added lines in a diff.
     */
    public function file(string $path, ?string $content): ?string
    {
        foreach ($this->files as $id => $rule) {
            if (! PathPattern::matchesAny((array) ($rule['patterns'] ?? []), $path)
                || PathPattern::matchesAny((array) ($rule['exclude'] ?? []), $path)) {
                continue;
            }

            $contains = (array) ($rule['contains'] ?? []);

            if ($contains !== []) {
                if ($content === null || ! $this->containsAny($content, $contains)) {
                    continue;
                }

                foreach ((array) ($rule['unless'] ?? []) as $pattern) {
                    if (preg_match((string) $pattern, $content) === 1 && ! $this->containsOutside($content, $contains, (string) $pattern)) {
                        continue 2;
                    }
                }
            }

            return (string) $id;
        }

        return null;
    }

    /**
     * Whether the sensitive-file rule needs the file's content.
     */
    public function needsContent(string $path): bool
    {
        foreach ($this->files as $rule) {
            if (($rule['contains'] ?? []) !== [] && PathPattern::matchesAny((array) ($rule['patterns'] ?? []), $path)) {
                return true;
            }
        }

        return false;
    }

    public static function fingerprint(string $rule, string $value): string
    {
        return substr(hash('sha256', $rule."\0".$value), 0, 16);
    }

    /**
     * Bits per character; random keys score high, "aaaa" scores 0.
     */
    public static function entropy(string $value): float
    {
        $length = strlen($value);

        if ($length === 0) {
            return 0.0;
        }

        $entropy = 0.0;

        foreach (count_chars($value, 1) as $count) {
            $share = $count / $length;
            $entropy -= $share * log($share, 2);
        }

        return $entropy;
    }

    private function real(string $value, float $entropy): bool
    {
        if ($entropy > 0 && self::entropy($value) < $entropy) {
            return false;
        }

        foreach ($this->placeholders as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $keywords
     */
    private function hasKeyword(string $lower, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (str_contains($lower, (string) $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $content, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($content, (string) $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a "contains" text is there outside the lines $unless allows,
     * e.g. a literal _authToken next to one read from the environment.
     *
     * @param  list<string>  $needles
     */
    private function containsOutside(string $content, array $needles, string $unless): bool
    {
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match($unless, $line) !== 1 && $this->containsAny($line, $needles)) {
                return true;
            }
        }

        return false;
    }
}
