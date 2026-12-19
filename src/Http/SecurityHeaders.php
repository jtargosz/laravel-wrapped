<?php

namespace Jtargosz\Wrapped\Http;

/**
 * The page runs only its own script and style files: no inline code, so
 * text from the repository (commit messages, names) cannot become a script.
 */
final class SecurityHeaders
{
    /**
     * @return array<string, string>
     */
    public static function page(): array
    {
        return [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'none'",
                "script-src 'self'",
                "style-src 'self'",
                "img-src 'self' data: blob:",
                "font-src 'self' data:",
                "connect-src 'self'",
                "base-uri 'none'",
                "form-action 'self'",
                "frame-ancestors 'none'",
            ]),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            // The story describes the team's year; it must not sit in shared caches.
            'Cache-Control' => 'no-store, private',
        ];
    }

    /**
     * A card is an SVG document: opened on its own it may use its inline
     * style and the fonts inside it, and nothing else.
     *
     * @return array<string, string>
     */
    public static function card(): array
    {
        return [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data:",
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
        ];
    }
}
