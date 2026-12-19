<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Secrets\SecretScanner;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * "Did a key leak?": secrets and sensitive files the period's commits
 * added, and the ones still in HEAD. No value is ever stored.
 */
final class SecretsSection implements Section
{
    public const ID = 'secrets';

    public const DEFAULT_SECONDS = 300;

    public function __construct(private SecretScanner $scanner) {}

    public function id(): string
    {
        return self::ID;
    }

    public function run(SectionContext $context): SectionResult
    {
        $repository = $context->repository;

        if (! $repository->hasHistory()) {
            return SectionResult::skipped(self::ID, Note::info('no-history', 'There is no Git history to read.'));
        }

        $config = is_array($context->config['secrets'] ?? null) ? $context->config['secrets'] : [];
        $exclude = array_values(array_filter((array) ($config['exclude'] ?? []), 'is_string'));
        $ignored = array_flip(array_values(array_filter((array) ($config['ignore_fingerprints'] ?? []), 'is_string')));
        $seconds = is_numeric($config['max_seconds'] ?? null) && $config['max_seconds'] > 0 ? (float) $config['max_seconds'] : self::DEFAULT_SECONDS;
        $deadline = min($context->deadline ?? PHP_FLOAT_MAX, microtime(true) + $seconds);

        $history = $this->scanner->history($repository, $context->period, $exclude, $deadline);
        $head = $this->scanner->head($repository, $exclude, $deadline);
        $atHead = [];

        foreach ($head['findings'] as $finding) {
            $atHead[$finding['fingerprint']] = $finding;
        }

        $findings = [];
        $ignoredCount = 0;

        foreach ($history['findings'] as $finding) {
            $key = $finding['fingerprint'];

            if (isset($ignored[$key])) {
                $ignoredCount++;

                continue;
            }

            // The first commit that added it; later copies are the same leak.
            $findings[$key] ??= $finding + ['inHead' => isset($atHead[$key]), 'headFile' => $atHead[$key]['file'] ?? null, 'headLine' => $atHead[$key]['line'] ?? null];
        }

        foreach ($atHead as $key => $finding) {
            if (isset($ignored[$key])) {
                $ignoredCount++;

                continue;
            }

            // At HEAD but added before the period.
            $findings[$key] ??= $finding + ['inHead' => true, 'headFile' => $finding['file'], 'headLine' => $finding['line']];
        }

        $findings = array_values($findings);
        usort($findings, static fn (array $a, array $b): int => [(string) $a['date'], $a['file'], $a['rule']] <=> [(string) $b['date'], $b['file'], $b['rule']]);

        $notes = new Notes;
        $complete = $history['complete'] && $head['complete'];

        if (! $complete) {
            $notes->add(Note::warning(
                'secrets-partial',
                sprintf('The secret scan stopped after its time limit (%d s), so it covers part of the history.', (int) $seconds),
                'Run php artisan wrapped --only=secrets, or raise wrapped.secrets.max_seconds.'
            ));
        }

        if ($head['skipped'] > 0) {
            $notes->add(Note::info('secrets-skipped-files', sprintf('%d binary or larger than 1 MB %s at HEAD were not read.', $head['skipped'], $head['skipped'] === 1 ? 'file' : 'files')));
        }

        $data = [
            'complete' => $complete,
            'commits' => $history['commits'],
            'files' => $head['files'],
            'ignored' => $ignoredCount,
            'findings' => $findings,
            'summary' => [
                'found' => count($findings),
                'inHead' => count(array_filter($findings, static fn (array $finding): bool => $finding['inHead'])),
                'historyOnly' => count(array_filter($findings, static fn (array $finding): bool => ! $finding['inHead'])),
            ],
        ];

        return $complete ? SectionResult::ok(self::ID, $data, $notes) : SectionResult::partial(self::ID, $data, $notes);
    }
}
