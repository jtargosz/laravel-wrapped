<?php

/*
 * Where Laravel and its ecosystem keep each kind of file. Paths are relative
 * to the app folder. The first matching type wins, so the more specific
 * types come first (components before views).
 *
 * Checked on 15.12.2026 against laravel/laravel 10.x to 13.x, Livewire 2 to
 * 4, Filament 3 to 5 and the Inertia starter kits.
 */

return [

    'verified_at' => '2026-12-15',

    'types' => [
        'migrations' => ['database/migrations/**/*.php'],
        'models' => ['app/Models/**/*.php'],
        'controllers' => ['app/Http/Controllers/**/*.php'],
        'livewire' => [
            'app/Livewire/**/*.php',
            'app/Http/Livewire/**/*.php',
            // Livewire 4 single-file components carry a ⚡ in the file name.
            'resources/views/**/⚡*.blade.php',
        ],
        'filament' => ['app/Filament/**/*.php'],
        'jobs' => ['app/Jobs/**/*.php'],
        'mail' => ['app/Mail/**/*.php'],
        'notifications' => ['app/Notifications/**/*.php'],
        'events' => ['app/Events/**/*.php'],
        'listeners' => ['app/Listeners/**/*.php'],
        'policies' => ['app/Policies/**/*.php'],
        'commands' => ['app/Console/Commands/**/*.php'],
        'middleware' => ['app/Http/Middleware/**/*.php'],
        'requests' => ['app/Http/Requests/**/*.php'],
        'api_resources' => ['app/Http/Resources/**/*.php'],
        'rules' => ['app/Rules/**/*.php'],
        'enums' => ['app/Enums/**/*.php'],
        'actions' => ['app/Actions/**/*.php'],
        'observers' => ['app/Observers/**/*.php'],
        'components' => ['app/View/Components/**/*.php', 'resources/views/components/**/*.blade.php'],
        'pages' => ['resources/js/{Pages,pages}/**/*.{vue,jsx,tsx,svelte}'],
        'views' => ['resources/views/**/*.blade.php'],
        'factories' => ['database/factories/**/*.php'],
        'seeders' => ['database/seeders/**/*.php', 'database/seeds/**/*.php'],
        'routes' => ['routes/*.php'],
        'tests' => ['tests/**/*Test.php'],
    ],

    /*
     * Lines that start a test, counted with git grep (POSIX regular
     * expressions): PHPUnit methods, the #[Test] attribute, @test, and Pest's
     * it() and test().
     */
    'test_patterns' => [
        'function[[:space:]]+test',
        '#\[Test\]',
        '@test([[:space:]]|$)',
        '^[[:space:]]*(it|test)[[:space:]]*\(',
    ],

    'test_paths' => ['tests'],

    // Folders where TODO comments are someone else's.
    'todo_exclude' => ['vendor', 'node_modules', 'public', 'storage', 'bootstrap/cache'],

];
