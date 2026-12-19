<?php

namespace Jtargosz\Wrapped\Report;

final class Terminal
{
    private const ASCII = [
        '→' => '->',
        '–' => '-',
        '−' => '-',
        '·' => '-',
        '…' => '...',
        '✓' => 'ok',
        '✗' => 'x',
        '●' => '*',
        '░' => '.',
        '▒' => ':',
        '▓' => '+',
        '█' => '#',
    ];

    /**
     * Symbols turn into garbage in Windows consoles that are not set to the
     * UTF-8 code page (65001), so text falls back to ASCII there.
     */
    public static function supportsUnicode(): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return true;
        }

        return function_exists('sapi_windows_cp_get') && sapi_windows_cp_get() === 65001;
    }

    /**
     * Replaces the symbols Wrapped prints itself; text from the repository stays as it is.
     */
    public static function ascii(string $text): string
    {
        return strtr($text, self::ASCII);
    }
}
