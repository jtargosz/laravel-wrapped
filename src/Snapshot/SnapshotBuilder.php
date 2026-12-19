<?php

namespace Jtargosz\Wrapped\Snapshot;

use Jtargosz\Wrapped\Support\Clock;
use Throwable;

/**
 * Runs the sections and saves the snapshot. A saved snapshot with the same
 * fingerprint is reused; only missing sections and sections that failed
 * run again, unless --fresh asks for everything.
 */
final class SnapshotBuilder
{
    /**
     * @param  list<Section>  $sections  in the order they run
     */
    public function __construct(
        private array $sections,
        private SnapshotStore $store,
        private Clock $clock,
        private string $laravelVersion = '',
    ) {}

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(static fn (Section $section): string => $section->id(), $this->sections);
    }

    /**
     * @param  list<string>|null  $only  run only these sections, keep the others from the saved snapshot
     * @param  callable(string, SectionResult): void|null  $progress  called after each section
     * @param  callable(string, callable(): SectionResult): SectionResult|null  $wrap  runs each section, e.g. inside a console task
     */
    public function build(
        BuildRequest $request,
        ?array $only = null,
        bool $fresh = false,
        ?callable $progress = null,
        ?float $deadline = null,
        ?callable $wrap = null,
    ): Snapshot {
        $snapshot = $fresh ? null : $this->reusable($request);
        $snapshot ??= new Snapshot(
            $request->key(),
            $request->fingerprint(),
            $request->meta($this->clock->now()->format(DATE_ATOM), $this->laravelVersion),
            [],
            $request->notes->toArray(),
        );

        foreach ($this->sections as $section) {
            $id = $section->id();

            if ($only !== null && ! in_array($id, $only, true)) {
                continue;
            }

            $saved = $snapshot->section($id);

            if ($only === null && ! $fresh && $saved !== null && $saved->status !== SectionStatus::Error) {
                continue;
            }

            $context = new SectionContext(
                $request->period,
                $request->repository,
                $this->clock,
                $snapshot,
                $request->offline,
                $request->database,
                $deadline,
                $request->external,
                $request->config,
                $request->connection,
                $request->probeTls,
            );
            $run = fn (): SectionResult => $this->run($section, $context);
            $result = $wrap !== null ? $wrap($id, $run) : $run();

            $snapshot = $snapshot->withSection($result);

            if ($progress !== null) {
                $progress($id, $result);
            }
        }

        $this->store->save($snapshot);

        return $snapshot;
    }

    /**
     * The saved snapshot when it was built from the same HEAD, period,
     * version and config.
     */
    public function reusable(BuildRequest $request): ?Snapshot
    {
        $saved = $this->store->load($request->key());

        return $saved !== null && $saved->fingerprint === $request->fingerprint() ? $saved : null;
    }

    private function run(Section $section, SectionContext $context): SectionResult
    {
        $started = microtime(true);

        try {
            $result = $section->run($context);
        } catch (Throwable $exception) {
            $result = SectionResult::error($section->id(), $exception);
        }

        return $result->withDuration((int) round((microtime(true) - $started) * 1000));
    }
}
