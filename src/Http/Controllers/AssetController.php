<?php

namespace Jtargosz\Wrapped\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the page's script and stylesheet from resources/dist. Only the
 * files listed here can be read; the route pattern already rejects paths.
 */
final class AssetController
{
    private const FILES = [
        'wrapped.js' => 'text/javascript; charset=utf-8',
        'wrapped.css' => 'text/css; charset=utf-8',
    ];

    /**
     * Not behind the gate: the files hold no data, and the "not allowed"
     * page needs its stylesheet too.
     */
    public function show(string $file): Response
    {
        if (! isset(self::FILES[$file])) {
            abort(404);
        }

        $path = __DIR__.'/../../../resources/dist/'.$file;

        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => self::FILES[$file],
            'X-Content-Type-Options' => 'nosniff',
            // URLs carry the build id, so a new version is a new URL.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
