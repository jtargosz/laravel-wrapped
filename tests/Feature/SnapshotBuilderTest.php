<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Git\RepositoryState;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Snapshot\BuildRequest;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\SnapshotBuilder;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\FakeSection;
use Jtargosz\Wrapped\Tests\TestCase;
use RuntimeException;

final class SnapshotBuilderTest extends TestCase
{
    public function test_snapshot_is_saved_next_to_a_gitignore(): void
    {
        [$builder, $store] = $this->builder([new FakeSection('activity')]);

        $snapshot = $builder->build($this->request());

        $this->assertFileExists($store->path('2026'));
        $this->assertSame("*\n", file_get_contents($store->directory().DIRECTORY_SEPARATOR.'.gitignore'));
        $this->assertSame([], glob($store->directory().DIRECTORY_SEPARATOR.'*.tmp'));
        $this->assertSame(['runs' => 1], $store->load('2026')?->data('activity'));
        $this->assertSame('Acme Shop', $snapshot->meta['project']);
        $this->assertSame('2026', $snapshot->meta['period']['key']);
    }

    public function test_saved_snapshot_is_reused_for_the_same_head(): void
    {
        $section = new FakeSection('activity');
        [$builder] = $this->builder([$section]);

        $builder->build($this->request());
        $builder->build($this->request());

        $this->assertSame(1, $section->runs);
    }

    public function test_fresh_reads_everything_again(): void
    {
        $section = new FakeSection('activity');
        [$builder] = $this->builder([$section]);

        $builder->build($this->request());
        $snapshot = $builder->build($this->request(), null, true);

        $this->assertSame(2, $section->runs);
        $this->assertSame(['runs' => 2], $snapshot->data('activity'));
    }

    public function test_new_commit_or_config_change_builds_again(): void
    {
        $section = new FakeSection('activity');
        [$builder] = $this->builder([$section]);

        $builder->build($this->request('aaa'));
        $builder->build($this->request('bbb'));
        $builder->build($this->request('bbb', ['name' => 'Renamed']));

        $this->assertSame(3, $section->runs);
    }

    public function test_failing_section_does_not_stop_the_others(): void
    {
        $broken = new FakeSection('broken', new RuntimeException('boom'));
        $after = new FakeSection('after');
        [$builder] = $this->builder([$broken, $after]);

        $snapshot = $builder->build($this->request());

        $this->assertSame(SectionStatus::Error, $snapshot->section('broken')?->status);
        $this->assertSame('RuntimeException: boom', $snapshot->section('broken')?->error);
        $this->assertSame(SectionStatus::Ok, $snapshot->section('after')?->status);
    }

    public function test_failed_section_runs_again_next_time(): void
    {
        $broken = new FakeSection('broken', new RuntimeException('boom'));
        $fine = new FakeSection('fine');
        [$builder] = $this->builder([$broken, $fine]);

        $builder->build($this->request());
        $builder->build($this->request());

        $this->assertSame(2, $broken->runs);
        $this->assertSame(1, $fine->runs);
    }

    public function test_only_runs_the_named_sections_and_keeps_the_rest(): void
    {
        $first = new FakeSection('first');
        $second = new FakeSection('second');
        [$builder] = $this->builder([$first, $second]);

        $builder->build($this->request());
        $snapshot = $builder->build($this->request(), ['second']);

        $this->assertSame(1, $first->runs);
        $this->assertSame(2, $second->runs);
        $this->assertSame(['runs' => 1], $snapshot->data('first'));
        $this->assertSame(['runs' => 2], $snapshot->data('second'));
    }

    public function test_progress_is_reported_after_each_section(): void
    {
        [$builder] = $this->builder([new FakeSection('first'), new FakeSection('second')]);
        $seen = [];

        $builder->build($this->request(), null, false, static function (string $id, SectionResult $result) use (&$seen): void {
            $seen[] = $id.':'.$result->status->value;
        });

        $this->assertSame(['first:ok', 'second:ok'], $seen);
    }

    public function test_another_folder_gets_its_own_snapshot_file(): void
    {
        $request = $this->request('aaa', [], true);

        $this->assertMatchesRegularExpression('/^2026-shop-[0-9a-f]{8}$/', $request->key());
    }

    public function test_broken_snapshot_file_is_ignored(): void
    {
        $section = new FakeSection('activity');
        [$builder, $store] = $this->builder([$section]);
        mkdir($store->directory(), 0775, true);
        file_put_contents($store->path('2026'), '{"schemaVersion": 1, "key": ');

        $builder->build($this->request());

        $this->assertSame(1, $section->runs);
        $this->assertNotNull($store->load('2026'));
    }

    /**
     * @param  list<Section>  $sections
     * @return array{0: SnapshotBuilder, 1: SnapshotStore}
     */
    private function builder(array $sections): array
    {
        $store = new SnapshotStore($this->temporaryDirectory().DIRECTORY_SEPARATOR.'wrapped');

        return [new SnapshotBuilder($sections, $store, FixedClock::at('2026-12-15 10:00:00'), '13.0.0'), $store];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function request(string $head = 'aaa', array $config = [], bool $external = false): BuildRequest
    {
        $period = (new PeriodResolver(FixedClock::at('2026-12-15 10:00:00')))->resolve();
        $repository = new RepositoryInfo(RepositoryState::Ready, '/work/shop', '/work/shop', '', $head, 'main');

        return new BuildRequest($period, $repository, 'Acme Shop', $external, new Notes, $config);
    }
}
