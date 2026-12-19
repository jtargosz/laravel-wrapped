<?php

namespace Jtargosz\Wrapped\Code;

/**
 * Finds patterns in raw Blade templates. Everything Blade prints as plain
 * text is blanked out first, keeping line numbers, so it is not reported:
 * verbatim blocks, comments and echoes escaped with @.
 */
final class BladeScanner
{
    /**
     * In the order Blade compiles them, with the patterns of BladeCompiler.
     * A verbatim block written as @@verbatim is not a block. An echo written
     * with a leading @, such as @{{ }}, is printed without the @.
     */
    private const PLAIN_TEXT = [
        '/(?<!@)@verbatim(.*?)@endverbatim/s',
        '/\{\{--.*?--\}\}/s',
        '/@\{!!.*?!!\}/s',
        '/@\{\{.*?\}\}/s',
    ];

    /**
     * @return list<array{line: int, match: string}>
     */
    public static function find(SourceFile $file, string $pattern): array
    {
        $contents = self::withoutPlainText($file->contents);

        if (preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $found = [];

        foreach ($matches[0] as [$text, $offset]) {
            $found[] = [
                'line' => substr_count($contents, "\n", 0, $offset) + 1,
                'match' => $text,
            ];
        }

        return $found;
    }

    public static function withoutPlainText(string $contents): string
    {
        $blank = static fn (array $match): string => (string) preg_replace('/[^\n]/', ' ', $match[0]);

        foreach (self::PLAIN_TEXT as $pattern) {
            $contents = (string) preg_replace_callback($pattern, $blank, $contents);
        }

        return $contents;
    }
}
