<?php

namespace Laravel\Boost\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands in for Laravel Boost's middleware, which adds an inline
 * browser-logs script to every HTML response in the web group.
 */
class InjectBoost
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $content = (string) $response->getContent();

        if (str_contains($content, '</head>')) {
            $response->setContent(str_replace('</head>', '<script id="browser-logger-active">/* injected */</script></head>', $content));
        }

        return $response;
    }
}
