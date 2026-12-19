<?php

namespace Jtargosz\Wrapped\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Jtargosz\Wrapped\Period\InvalidPeriod;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\SnapshotBuilder;
use Jtargosz\Wrapped\Support\RunFactory;

/**
 * Builds one section per request, so each step fits in PHP's
 * max_execution_time. The page calls it once for every section.
 */
final class BuildController
{
    public function __construct(
        private RunFactory $runs,
        private SnapshotBuilder $builder,
    ) {}

    public function build(Request $request, string $section): JsonResponse
    {
        if (Gate::denies('viewWrapped')) {
            abort(403);
        }

        if (! in_array($section, $this->builder->ids(), true)) {
            abort(404);
        }

        try {
            $run = $this->runs->request(
                $this->query($request, 'year'),
                $this->query($request, 'from'),
                $this->query($request, 'to'),
            );
        } catch (InvalidPeriod|InvalidArgumentException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }

        $snapshot = $this->builder->build($run, [$section], false, null, microtime(true) + $this->stepSeconds());
        $result = $snapshot->section($section);

        return new JsonResponse([
            'section' => $section,
            'status' => $result?->status->value,
            'durationMs' => $result?->durationMs,
            'hint' => $result?->status === SectionStatus::Partial || $result?->status === SectionStatus::Error
                ? 'Run php artisan wrapped in the terminal for the full numbers.'
                : null,
        ]);
    }

    /**
     * At most the configured step time, and always 5 s below max_execution_time.
     */
    private function stepSeconds(): float
    {
        $configured = (float) config('wrapped.page.step_seconds', 25);
        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? max(1.0, min($configured, $limit - 5)) : max(1.0, $configured);
    }

    private function query(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
