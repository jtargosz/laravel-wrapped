<?php

/*
 * Badges are earned when a metric reaches its threshold. When more than
 * three are earned, the ones furthest above their threshold are shown.
 *
 * "min" is a floor that must also be reached, so two late commits in a
 * quiet year do not make a Night Owl.
 */

return [

    'verified_at' => '2026-12-15',

    'show' => 3,

    'badges' => [
        'night-owl' => [
            'name' => 'Night Owl',
            // Share of commits between 22:00 and 04:59 on the author's clock.
            'metric' => 'night_share',
            'threshold' => 0.2,
            'min' => 10,
        ],
        'weekend-warrior' => [
            'name' => 'Weekend Warrior',
            'metric' => 'weekend_share',
            'threshold' => 0.2,
            'min' => 5,
        ],
        'streak-runner' => [
            'name' => 'Streak Runner',
            'metric' => 'streak_days',
            'threshold' => 7,
        ],
        'migration-architect' => [
            'name' => 'Migration Architect',
            'metric' => 'migrations_built',
            'threshold' => 10,
        ],
        'test-guardian' => [
            'name' => 'Test Guardian',
            // New tests in the period.
            'metric' => 'tests_added',
            'threshold' => 25,
        ],
        'todo-slayer' => [
            'name' => 'TODO Slayer',
            'metric' => 'todos_removed',
            'threshold' => 5,
        ],
        'ai-pair' => [
            'name' => 'AI Pair',
            'metric' => 'ai_share',
            'threshold' => 0.25,
            'min' => 5,
        ],
        'fast-patcher' => [
            'name' => 'Fast Patcher',
            // Known vulnerabilities patched within 7 days of publication; three make a habit.
            'metric' => 'fast_patches',
            'threshold' => 3,
        ],
        'ahead-of-the-advisory' => [
            'name' => 'Ahead of the Advisory',
            // Vulnerable versions updated away before the advisory came out.
            'metric' => 'patched_before',
            'threshold' => 1,
        ],
        'data-guardian' => [
            'name' => 'Data Guardian',
            // Every sensitive field encrypted or hashed in its model, none written to logs.
            'metric' => 'data_guardian',
            'threshold' => 1.0,
        ],
        'privacy-by-design' => [
            'name' => 'Privacy by Design',
            // Privacy features shipped during the period: audit log, retention, encryption...
            'metric' => 'privacy_shipped',
            'threshold' => 2,
        ],
        'long-term-safe' => [
            'name' => 'Long-Term Safe',
            // Every cell of the "harvest now, decrypt later" matrix is ready.
            'metric' => 'long_term_safe',
            'threshold' => 1.0,
        ],
        'quantum-aware' => [
            'name' => 'Quantum Aware',
            // AES-256 everywhere and no crypto category left unknown.
            'metric' => 'quantum_aware',
            'threshold' => 1.0,
        ],
        'quantum-ready' => [
            'name' => 'Quantum Ready',
            // AES-256, no RSA or elliptic curves in code and packages, OpenSSL 3.5+.
            'metric' => 'quantum_ready',
            'threshold' => 1.0,
        ],
        'injection-hunter' => [
            'name' => 'Injection Hunter',
            // SQL or command injection risks that were in the code at the start and are gone.
            'metric' => 'injections_fixed',
            'threshold' => 1,
        ],
        'security-fixer' => [
            'name' => 'Security Fixer',
            // Code risks of any check fixed during the period.
            'metric' => 'code_fixed',
            'threshold' => 3,
        ],
        'clean-history' => [
            'name' => 'Clean History',
            // A complete secret scan of the period and of HEAD found nothing.
            'metric' => 'secrets_clean',
            'threshold' => 1.0,
        ],
        'supply-chain-guard' => [
            'name' => 'Supply Chain Guard',
            // Every npm version checked on OSV.dev, none malicious, all from the npm registry.
            'metric' => 'supply_chain_clean',
            'threshold' => 1.0,
        ],
        'always-supported' => [
            'name' => 'Always Supported',
            // Laravel and PHP got security fixes on every day of the period.
            'metric' => 'supported_share',
            'threshold' => 1.0,
        ],
    ],

];
