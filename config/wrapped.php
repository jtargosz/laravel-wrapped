<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Project name
    |--------------------------------------------------------------------------
    |
    | The name on the slides and cards. When empty, Wrapped uses APP_NAME,
    | then the "name" in composer.json, then the folder name.
    |
    */

    'name' => env('WRAPPED_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Git
    |--------------------------------------------------------------------------
    |
    | Wrapped reads the history with the git command line. Set the full path
    | when git is not on the PATH, for example
    | C:\Program Files\Git\cmd\git.exe. The timeout is in seconds for one
    | git command.
    |
    */

    'git' => [
        'binary' => env('WRAPPED_GIT_BINARY', 'git'),
        'timeout' => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Repository
    |--------------------------------------------------------------------------
    |
    | The folder whose history the page and the command summarize. Empty
    | means this app's base path.
    |
    */

    'repository' => env('WRAPPED_REPOSITORY'),

    /*
    |--------------------------------------------------------------------------
    | Page
    |--------------------------------------------------------------------------
    |
    | The story at /wrapped. Who may open it is decided by the
    | "viewWrapped" gate; without one of your own, only the "local"
    | environment is allowed. Define the gate in a service provider:
    |
    |     Gate::define('viewWrapped', fn ($user) => $user?->is_admin);
    |
    */

    'page' => [
        'enabled' => env('WRAPPED_PAGE', true),
        'path' => 'wrapped',
        'middleware' => ['web'],
        // Seconds one build step may take; it also stays 5 s below max_execution_time.
        'step_seconds' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Share cards
    |--------------------------------------------------------------------------
    |
    | Cards are SVG images of the public slides: "Share card" on the page
    | turns them into PNG files, and `php artisan wrapped --cards=folder`
    | writes them for a README. Private slides never get a card.
    |
    | "branding" puts "Laravel Wrapped" and the package link at the bottom
    | of each card and in "Copy summary". Set it to false for plain cards.
    |
    */

    'cards' => [
        'branding' => env('WRAPPED_CARDS_BRANDING', true),
        // The "Sensitive data map" card names the categories (Health, National
        // identifiers, ...) only when this is true; by default it gives counts.
        'show_sensitive_categories' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Secrets
    |--------------------------------------------------------------------------
    |
    | The scan of the period's commits and of the files at HEAD for API keys,
    | private keys and files such as .env. Values are never stored or shown:
    | a finding has the rule, the file, the commit and a fingerprint.
    |
    | "exclude": more paths to leave out, e.g. 'tests/fixtures/**'.
    | "ignore_fingerprints": findings you checked, by the fingerprint shown
    | on the "Secrets found" slide.
    | "max_seconds": the scan stops after this and marks itself partial. A
    | page build step also stops at its own limit.
    |
    */

    'secrets' => [
        'exclude' => [],
        'ignore_fingerprints' => [],
        'max_seconds' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Code risks
    |--------------------------------------------------------------------------
    |
    | The code checks of laravel/scorecard (SQL injection, mass assignment,
    | command injection, unserialize, unescaped Blade) run on the code at the
    | start of the period and at its end. Silence one finding with a comment
    | on its line or the line above, with a reason:
    |
    |     // wrapped-ignore sql-injection-raw: the column comes from a fixed list
    |
    | "scorecard-ignore" comments work too. "blade_safe_expressions" lists
    | {!! !!} expressions your team made safe, e.g. 'markdown(*)'.
    |
    */

    'code' => [
        'blade_safe_expressions' => [],
    ],

];
