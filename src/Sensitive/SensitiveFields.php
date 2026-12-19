<?php

namespace Jtargosz\Wrapped\Sensitive;

use Illuminate\Support\Str;

/**
 * Matches column names against resources/data/sensitive-fields.php.
 */
final class SensitiveFields
{
    /** @var array<string, list<list<string>>> category => patterns as word lists */
    private array $patterns = [];

    /** @var array<string, true> */
    private array $exclude;

    /** @var list<string> */
    private array $lastWords;

    /** @var array<string, list<string>> column => words of table names where it is not sensitive */
    private array $excludeInTables = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(private array $data)
    {
        foreach ((array) ($data['categories'] ?? []) as $category => $info) {
            foreach ((array) ($info['patterns'] ?? []) as $pattern) {
                $this->patterns[(string) $category][] = explode('_', strtolower((string) $pattern));
            }
        }

        $this->exclude = array_fill_keys(array_map('strtolower', (array) ($data['exclude'] ?? [])), true);
        $this->lastWords = array_map('strtolower', (array) ($data['exclude_last_words'] ?? []));

        foreach ((array) ($data['exclude_in_tables'] ?? []) as $column => $words) {
            $this->excludeInTables[strtolower((string) $column)] = array_map('strtolower', (array) $words);
        }
    }

    public static function fromFile(): self
    {
        return new self((array) require __DIR__.'/../../resources/data/sensitive-fields.php');
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->data;
    }

    public function categoryName(string $category): string
    {
        return (string) ($this->data['categories'][$category]['name'] ?? $category);
    }

    /**
     * The category of a column, or null. "patientDiagnosis" and
     * "patient_diagnosis" are the same column name. The table tells some
     * columns apart: "fingerprint" of user_devices identifies a browser.
     */
    public function category(string $column, ?string $table = null): ?string
    {
        $column = trim($column);
        // "IBAN" is one word, not I_B_A_N.
        $snake = $column === strtoupper($column) ? strtolower($column) : Str::snake($column);

        if ($snake === '' || isset($this->exclude[$snake])) {
            return null;
        }

        if ($table !== null && isset($this->excludeInTables[$snake])
            && array_intersect(explode('_', Str::snake(trim($table))), $this->excludeInTables[$snake]) !== []) {
            return null;
        }

        $words = array_values(array_filter(explode('_', $snake), static fn (string $word): bool => $word !== ''));
        $last = count($words) - 1;

        foreach ($this->patterns as $category => $patterns) {
            foreach ($patterns as $pattern) {
                $end = $this->find($words, $pattern);

                // "diagnosis_count" describes diagnoses; "national_id" is the data.
                if ($end !== null && ($end === $last || ! in_array($words[$last], $this->lastWords, true))) {
                    return $category;
                }
            }
        }

        return null;
    }

    /**
     * Where $pattern ends in $words, or null.
     *
     * @param  list<string>  $words
     * @param  list<string>  $pattern
     */
    private function find(array $words, array $pattern): ?int
    {
        $length = count($pattern);

        for ($start = 0; $start + $length <= count($words); $start++) {
            if (array_slice($words, $start, $length) === $pattern) {
                return $start + $length - 1;
            }
        }

        return null;
    }
}
