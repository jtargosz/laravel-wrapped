<?php

/*
 * Files that should not be in Git at all, whatever is inside. Paths are
 * relative to the app folder; "*" stays in one folder, "**" crosses them.
 *
 * - "exclude": committed on purpose (templates, schema dumps).
 * - "contains": only a file with one of these texts counts (a .pem can be
 *   a public certificate; an .npmrc without a token is harmless).
 */
return [
    'verified_at' => '2026-12-18',

    'files' => [
        'env-file' => [
            'name' => 'Environment file',
            // The .env of a real environment and its copies. Templates under other
            // names (.env.example.complete in BookStack, .env.captcha in Pixelfed)
            // and .env.testing or .env.ci, which Laravel projects commit on
            // purpose, are not listed; keys inside any file are still found by
            // the secret rules.
            'patterns' => array_merge(...array_map(static fn (string $name): array => [$name, '**/'.$name], [
                '.env', '.env.local', '.env.*.local', '.env.prod', '.env.production', '.env.staging', '.env.stage',
                '.env.live', '.env.dev', '.env.development', '.env.backup', '.env.bak', '.env.old', '.env.orig', '.env.save',
            ])),
            'exclude' => ['**.example', '**.dist', '**.sample', '**.template'],
        ],
        'composer-auth' => [
            'name' => 'Composer auth.json',
            'patterns' => ['auth.json', '**/auth.json'],
            'exclude' => ['node_modules/**', 'vendor/**'],
        ],
        'passport-key' => [
            'name' => 'Laravel Passport private key',
            'patterns' => ['**/oauth-private.key'],
        ],
        'pem-private-key' => [
            'name' => 'Private key file',
            'patterns' => ['**/*.pem', '**/*.key'],
            'contains' => ['PRIVATE KEY'],
        ],
        'ssh-key' => [
            'name' => 'SSH private key',
            'patterns' => ['**/id_rsa', '**/id_dsa', '**/id_ecdsa', '**/id_ed25519'],
        ],
        'keystore' => [
            'name' => 'Certificate store',
            'patterns' => ['**/*.p12', '**/*.pfx', '**/*.jks', '**/*.keystore'],
        ],
        'npmrc-token' => [
            'name' => '.npmrc with a token',
            'patterns' => ['.npmrc', '**/.npmrc'],
            'contains' => ['_authToken=', '_auth=', '_password='],
            // "_authToken=${NPM_TOKEN}" reads the token from the environment.
            'unless' => ['/_authToken=\$\{/'],
        ],
        'database-dump' => [
            'name' => 'Database dump',
            // A dump has rows; a script that only creates a database or grants
            // rights (BookStack's dev/docker/init.db/01.sql) does not.
            'patterns' => ['**/*.sql'],
            'contains' => ['INSERT INTO', 'insert into', 'COPY ', ' FROM stdin;'],
            // php artisan schema:dump writes structure only, and tests may ship fixtures.
            'exclude' => ['database/schema/**', 'tests/**', 'vendor/**', 'node_modules/**'],
        ],
        'database-file' => [
            'name' => 'Database file',
            // Compressed dumps and database files cannot be read here, so their name decides.
            'patterns' => ['**/*.sql.gz', '**/*.sql.zip', '**/*.dump', '**/*.sqlite', '**/*.sqlite3', '**/*.db'],
            'exclude' => ['database/schema/**', 'tests/**', 'vendor/**', 'node_modules/**'],
        ],
    ],

    /*
     * Never scanned for secrets: other people's code and build output,
     * where test fixtures with fake keys are common.
     */
    'skip' => [
        'vendor/**',
        'node_modules/**',
        'public/build/**',
        'public/vendor/**',
        '**/*.min.js',
        '**/*.map',
        'composer.lock',
        'package-lock.json',
        'yarn.lock',
        'pnpm-lock.yaml',
    ],
];
