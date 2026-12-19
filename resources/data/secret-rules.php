<?php

/*
 * Secrets that Wrapped looks for in added lines and in the files at HEAD.
 *
 * Most patterns are ported from gitleaks (https://github.com/gitleaks/gitleaks,
 * config/gitleaks.toml, MIT License, Copyright (c) 2019 Zachary Rice),
 * checked on 15.12.2026. Changes: PCRE syntax, Stripe live keys only (test
 * keys cannot move money), and Laravel's APP_KEY, which is not in gitleaks.
 *
 * - "keywords": a line is matched only when it contains one of them
 *   (lowercase), which keeps the scan fast.
 * - "regex": the first group, when there is one, is the secret.
 * - "entropy": the least Shannon entropy (bits per character) of the
 *   secret; placeholders such as "xxxx" stay below it.
 * - "files": only in files matching one of these patterns.
 * - "skip_files": not in files matching one of these patterns.
 * - "multiline": the secret is the line after the match (private keys).
 */
return [
    'verified_at' => '2026-12-18',

    'rules' => [
        'aws-access-token' => [
            'name' => 'AWS access key',
            'regex' => '/\b((?:A3T[A-Z0-9]|AKIA|ASIA|ABIA|ACCA)[A-Z2-7]{16})\b/',
            'keywords' => ['a3t', 'akia', 'asia', 'abia', 'acca'],
            'entropy' => 3,
        ],
        'github-pat' => [
            'name' => 'GitHub personal access token',
            'regex' => '/(ghp_[0-9a-zA-Z]{36})/',
            'keywords' => ['ghp_'],
            'entropy' => 3,
        ],
        'github-fine-grained-pat' => [
            'name' => 'GitHub fine-grained token',
            'regex' => '/(github_pat_\w{82})/',
            'keywords' => ['github_pat_'],
            'entropy' => 3,
        ],
        'github-oauth' => [
            'name' => 'GitHub OAuth token',
            'regex' => '/(gho_[0-9a-zA-Z]{36})/',
            'keywords' => ['gho_'],
            'entropy' => 3,
        ],
        'github-app-token' => [
            'name' => 'GitHub app token',
            'regex' => '/((?:ghu|ghs)_[0-9a-zA-Z]{36})/',
            'keywords' => ['ghu_', 'ghs_'],
            'entropy' => 3,
        ],
        'github-refresh-token' => [
            'name' => 'GitHub refresh token',
            'regex' => '/(ghr_[0-9a-zA-Z]{36})/',
            'keywords' => ['ghr_'],
            'entropy' => 3,
        ],
        'gitlab-pat' => [
            'name' => 'GitLab personal access token',
            'regex' => '/(glpat-[\w-]{20})/',
            'keywords' => ['glpat-'],
            'entropy' => 3,
        ],
        'gitlab-ptt' => [
            'name' => 'GitLab pipeline trigger token',
            'regex' => '/(glptt-[0-9a-f]{40})/',
            'keywords' => ['glptt-'],
            'entropy' => 3,
        ],
        'gitlab-rrt' => [
            'name' => 'GitLab runner registration token',
            'regex' => '/(GR1348941[\w-]{20})/',
            'keywords' => ['gr1348941'],
            'entropy' => 3,
        ],
        'stripe-live-key' => [
            'name' => 'Stripe live key',
            'regex' => '/\b((?:sk|rk)_live_[a-zA-Z0-9]{10,99})(?:[`\'"\s;]|\\\\[nr]|$)/',
            'keywords' => ['sk_live', 'rk_live'],
            'entropy' => 2,
        ],
        'slack-bot-token' => [
            'name' => 'Slack bot token',
            'regex' => '/(xoxb-[0-9]{10,13}-[0-9]{10,13}[a-zA-Z0-9-]*)/',
            'keywords' => ['xoxb'],
            'entropy' => 3,
        ],
        'slack-user-token' => [
            'name' => 'Slack user token',
            'regex' => '/(xox[pe](?:-[0-9]{10,13}){3}-[a-zA-Z0-9-]{28,34})/',
            'keywords' => ['xoxp-', 'xoxe-'],
            'entropy' => 2,
        ],
        'slack-app-token' => [
            'name' => 'Slack app token',
            'regex' => '/(xapp-\d-[A-Z0-9]+-\d+-[a-z0-9]+)/i',
            'keywords' => ['xapp'],
            'entropy' => 2,
        ],
        'slack-webhook-url' => [
            'name' => 'Slack webhook',
            'regex' => '#((?:https?://)?hooks\.slack\.com/(?:services|workflows|triggers)/[A-Za-z0-9+/]{43,56})#',
            'keywords' => ['hooks.slack.com'],
        ],
        'openai-api-key' => [
            'name' => 'OpenAI API key',
            'regex' => '/\b(sk-(?:proj|svcacct|admin)-(?:[A-Za-z0-9_-]{74}|[A-Za-z0-9_-]{58})T3BlbkFJ(?:[A-Za-z0-9_-]{74}|[A-Za-z0-9_-]{58})\b|sk-[a-zA-Z0-9]{20}T3BlbkFJ[a-zA-Z0-9]{20})(?:[`\'"\s;]|\\\\[nr]|$)/',
            'keywords' => ['t3blbkfj'],
            'entropy' => 3,
        ],
        'anthropic-api-key' => [
            'name' => 'Anthropic API key',
            'regex' => '/\b(sk-ant-(?:api03|admin01)-[a-zA-Z0-9_\-]{93}AA)(?:[`\'"\s;]|\\\\[nr]|$)/',
            'keywords' => ['sk-ant-api03', 'sk-ant-admin01'],
        ],
        'gcp-api-key' => [
            'name' => 'Google API key',
            'regex' => '/\b(AIza[\w-]{35})(?:[`\'"\s;]|\\\\[nr]|$)/',
            'keywords' => ['aiza'],
            'entropy' => 4,
        ],
        'sendgrid-api-token' => [
            'name' => 'SendGrid API key',
            'regex' => '/\b(SG\.(?i)[a-z0-9=_\-\.]{66})(?:[`\'"\s;]|\\\\[nr]|$)/',
            'keywords' => ['sg.'],
            'entropy' => 2,
        ],
        'twilio-api-key' => [
            'name' => 'Twilio API key',
            'regex' => '/(SK[0-9a-fA-F]{32})/',
            'keywords' => ['sk'],
            'entropy' => 3,
        ],
        'npm-access-token' => [
            'name' => 'npm access token',
            'regex' => '/\b(npm_[a-z0-9]{36})(?:[`\'"\s;]|\\\\[nr]|$)/i',
            'keywords' => ['npm_'],
            'entropy' => 2,
        ],
        'private-key' => [
            'name' => 'Private key',
            'regex' => '/-----BEGIN[ A-Z0-9_-]{0,100}PRIVATE KEY(?: BLOCK)?-----/i',
            'keywords' => ['-----begin'],
            'multiline' => true,
            // Keys made for tests (OIDC and HTTP signature tests in BookStack and
            // Pixelfed); a test key protects nothing.
            'skip_files' => ['tests/**', '**/tests/**', 'test/**', '**/Fixtures/**', '**/fixtures/**'],
        ],
        'laravel-app-key' => [
            'name' => 'Laravel APP_KEY',
            // Not in gitleaks. "php artisan key:generate" writes base64: and 32 random bytes.
            'regex' => '/^\s*APP_KEY\s*=\s*["\']?(base64:[A-Za-z0-9+\/]{43}=)/',
            'keywords' => ['app_key'],
            'files' => ['.env', '**/.env', '.env.*', '**/.env.*'],
            // The APP_KEY of tests (Pixelfed commits one in .env.testing) and of templates.
            'skip_files' => ['.env.testing', '**/.env.testing', '.env.ci', '**/.env.ci', '.env.dusk*', '**/.env.dusk*', '**.example', '**.dist', '**.sample', '**.template'],
            'entropy' => 3,
        ],
    ],

    /*
     * Values that look like secrets but are documentation or placeholders.
     */
    'placeholders' => [
        '/EXAMPLE/i',
        '/x{8,}/i',
        '/0{8,}/',
        '/(.)\1{11,}/',
        '/your[_-]?(?:api[_-]?)?(?:key|token|secret)/i',
    ],
];
