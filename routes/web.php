<?php

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Jtargosz\Wrapped\Http\Controllers\AssetController;
use Jtargosz\Wrapped\Http\Controllers\BuildController;
use Jtargosz\Wrapped\Http\Controllers\CardController;
use Jtargosz\Wrapped\Http\Controllers\PageController;

Route::group([
    'prefix' => trim((string) config('wrapped.page.path', 'wrapped'), '/'),
    'middleware' => (array) config('wrapped.page.middleware', ['web']),
    // Laravel Boost adds an inline browser-logs script to every HTML page in
    // the web group; the page's Content-Security-Policy would block it and
    // log an error, so the script is not added here at all.
    'excluded_middleware' => ['Laravel\Boost\Middleware\InjectBoost'],
    'as' => 'wrapped.',
], static function (): void {
    Route::get('/', [PageController::class, 'show'])->name('page');

    Route::post('build/{section}', [BuildController::class, 'build'])
        ->where('section', '[a-z][a-z0-9-]*')
        ->middleware(ThrottleRequests::class.':60,1')
        ->name('build');

    Route::get('cards/{slide}.svg', [CardController::class, 'show'])
        ->where('slide', '[a-z][a-z0-9-]*')
        ->name('card');

    Route::get('assets/{file}', [AssetController::class, 'show'])
        ->where('file', '[a-z0-9-]+\.(js|css)')
        ->name('asset');
});
