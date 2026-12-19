<?php

namespace Jtargosz\Wrapped\Cards;

/**
 * XML text and attribute values. Card text comes from commit messages,
 * names and file paths, so it is untrusted.
 */
final class Svg
{
    /**
     * $text as valid UTF-8 without characters XML forbids, escaped for
     * text content and attribute values.
     */
    public static function escape(string $text): string
    {
        return htmlspecialchars(self::clean($text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function clean(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        // XML 1.0 allows tab, newline, carriage return and these ranges only.
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }

    /**
     * $value with at most two decimals. Rounded with floor() rather than
     * round(): PHP 8.4 changed how round() treats values such as 420.725,
     * and a card must come out the same on every PHP version.
     */
    public static function number(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.2F', floor($value * 100 + 0.5) / 100), '0'), '.');

        return $formatted === '-0' ? '0' : $formatted;
    }
}
