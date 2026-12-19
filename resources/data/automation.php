<?php

/*
 * Who wrote a commit when it was not a person.
 *
 * A commit counts as AI-assisted when its author or one of its
 * Co-authored-by trailers matches an "ai_agent" entry. Bots are matched by
 * the author only. Names are compared without case; emails exactly
 * (lowercase) or with a regular expression.
 *
 * Checked against real commits found with the GitHub commit search on
 * 15.12.2026. OpenHands could not be checked (search rate limit) and is not
 * listed yet.
 */

return [

    'verified_at' => '2026-12-15',

    'ai_agent' => [
        [
            'name' => 'Claude Code',
            // Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
            'emails' => ['noreply@anthropic.com'],
            // The Claude GitHub app commits as claude[bot].
            'names' => ['claude[bot]'],
        ],
        [
            'name' => 'Cursor',
            // Co-authored-by: Cursor <cursoragent@cursor.com>
            'emails' => ['cursoragent@cursor.com'],
        ],
        [
            'name' => 'GitHub Copilot',
            // Author copilot-swe-agent[bot] <198982749+Copilot@users.noreply.github.com>,
            // Co-authored-by: Copilot <223556219+Copilot@users.noreply.github.com>
            'email_patterns' => ['/^\d+\+copilot@users\.noreply\.github\.com$/'],
            'names' => ['copilot-swe-agent[bot]'],
        ],
        [
            'name' => 'OpenAI Codex',
            // Co-authored-by: Codex <noreply@openai.com>
            'emails' => ['noreply@openai.com'],
        ],
        [
            'name' => 'Aider',
            // Co-authored-by: aider <noreply@aider.chat>
            'emails' => ['noreply@aider.chat'],
        ],
        [
            'name' => 'Jules',
            // google-labs-jules[bot] <161369871+google-labs-jules[bot]@users.noreply.github.com>
            'email_patterns' => ['/^\d+\+google-labs-jules\[bot\]@users\.noreply\.github\.com$/'],
            'names' => ['google-labs-jules[bot]'],
        ],
        [
            'name' => 'Devin',
            // devin-ai-integration[bot] <158243242+devin-ai-integration[bot]@users.noreply.github.com>
            'email_patterns' => ['/^\d+\+devin-ai-integration\[bot\]@users\.noreply\.github\.com$/'],
            'names' => ['devin-ai-integration[bot]'],
        ],
    ],

    'dependency_bot' => [
        [
            'name' => 'Dependabot',
            'email_patterns' => ['/^\d+\+dependabot(-preview)?\[bot\]@users\.noreply\.github\.com$/'],
            'names' => ['dependabot[bot]', 'dependabot-preview[bot]'],
        ],
        [
            'name' => 'Renovate',
            'emails' => ['bot@renovateapp.com'],
            'email_patterns' => ['/^\d+\+renovate\[bot\]@users\.noreply\.github\.com$/'],
            'names' => ['renovate[bot]', 'renovate bot'],
        ],
        [
            'name' => 'Snyk',
            'emails' => ['snyk-bot@snyk.io'],
            'names' => ['snyk bot', 'snyk-bot'],
        ],
        [
            'name' => 'Depfu',
            'names' => ['depfu[bot]'],
        ],
        [
            'name' => 'Laravel Shift',
            'emails' => ['shift@laravelshift.com'],
        ],
    ],

    'ci_bot' => [
        [
            'name' => 'GitHub Actions',
            'email_patterns' => ['/^\d+\+github-actions\[bot\]@users\.noreply\.github\.com$/'],
            'names' => ['github-actions[bot]', 'github-actions'],
        ],
        [
            'name' => 'StyleCI',
            'names' => ['styleci bot'],
        ],
        [
            'name' => 'pre-commit.ci',
            'names' => ['pre-commit-ci[bot]'],
        ],
    ],

];
