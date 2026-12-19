<?php

namespace Jtargosz\Wrapped\Support;

/**
 * Glob patterns for repository paths: "*" stays inside one folder, "**"
 * crosses folders, "?" is one character and "{a,b}" is either.
 */
final class PathPattern
{
    /** @var array<string, string> */
    private static array $compiled = [];

    public static function matches(string $pattern, string $path): bool
    {
        return preg_match(self::regex($pattern), ltrim(str_replace('\\', '/', $path), '/')) === 1;
    }

    /**
     * @param  list<string>  $patterns
     */
    public static function matchesAny(array $patterns, string $path): bool
    {
        foreach ($patterns as $pattern) {
            if (self::matches($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    public static function regex(string $pattern): string
    {
        if (isset(self::$compiled[$pattern])) {
            return self::$compiled[$pattern];
        }

        $regex = '';
        $length = strlen($pattern);
        $inGroup = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '*') {
                if (($pattern[$i + 1] ?? '') === '*') {
                    $i++;

                    // "**/" also matches no folder at all.
                    if (($pattern[$i + 1] ?? '') === '/') {
                        $i++;
                        $regex .= '(?:.*/)?';
                    } else {
                        $regex .= '.*';
                    }
                } else {
                    $regex .= '[^/]*';
                }
            } elseif ($char === '?') {
                $regex .= '[^/]';
            } elseif ($char === '{') {
                $inGroup = true;
                $regex .= '(?:';
            } elseif ($char === '}' && $inGroup) {
                $inGroup = false;
                $regex .= ')';
            } elseif ($char === ',' && $inGroup) {
                $regex .= '|';
            } else {
                $regex .= preg_quote($char, '#');
            }
        }

        return self::$compiled[$pattern] = '#^'.$regex.'$#u';
    }
}
