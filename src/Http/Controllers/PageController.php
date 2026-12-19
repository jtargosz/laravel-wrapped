<?php

namespace Jtargosz\Wrapped\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Jtargosz\Wrapped\Cards\ShareText;
use Jtargosz\Wrapped\Http\SecurityHeaders;
use Jtargosz\Wrapped\Period\InvalidPeriod;
use Jtargosz\Wrapped\Snapshot\SnapshotBuilder;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Support\RunFactory;
use Jtargosz\Wrapped\Wrapped;

/**
 * The story page. Without a snapshot it shows the build screen, which
 * builds one section per request; with an outdated one it shows the old
 * story and offers to rebuild.
 */
final class PageController
{
    public function __construct(
        private RunFactory $runs,
        private SnapshotBuilder $builder,
        private SnapshotStore $store,
        private StoryBuilder $stories,
        private ShareText $summary,
        private Clock $clock,
    ) {}

    public function show(Request $request): Response
    {
        if (Gate::denies('viewWrapped')) {
            return $this->respond('wrapped::forbidden', ['environment' => app()->environment()], 403);
        }

        $query = array_filter([
            'year' => $this->query($request, 'year'),
            'from' => $this->query($request, 'from'),
            'to' => $this->query($request, 'to'),
        ]);

        try {
            $run = $this->runs->request($query['year'] ?? null, $query['from'] ?? null, $query['to'] ?? null);
            $hide = Hide::parse($this->query($request, 'hide'));
        } catch (InvalidPeriod|InvalidArgumentException $e) {
            return $this->respond('wrapped::error', ['message' => $e->getMessage()], 422);
        }

        $saved = $this->store->load($run->key());
        $current = $saved !== null && $saved->fingerprint === $run->fingerprint();
        $missing = array_values(array_diff($this->builder->ids(), array_keys($saved?->sections() ?? [])));
        $page = [
            'project' => $hide->has(Hide::NAME) ? null : $run->projectName,
            'period' => $run->period,
            'sections' => $this->builder->ids(),
            // The script puts each section id in place of "xsection".
            'buildUrl' => route('wrapped.build', ['section' => 'xsection'] + $query),
            'assets' => substr(sha1(Wrapped::buildId()), 0, 10),
            'hide' => $hide->flags(),
            'query' => $query,
        ];

        $building = $saved === null || ($current && $missing !== []);
        $page['client'] = [
            'sections' => $page['sections'],
            'buildUrl' => $page['buildUrl'],
            'building' => $building,
            'stale' => ! $building && ! $current,
            'hide' => $hide->flags(),
            'labels' => array_combine($page['sections'], array_map(
                static fn (string $id): string => (string) trans('wrapped::story.console.reading.'.$id),
                $page['sections']
            )),
        ];

        if ($building) {
            return $this->respond('wrapped::page', $page + ['story' => null, 'stale' => false, 'notes' => [], 'cards' => [], 'summary' => '']);
        }

        $today = $this->clock->now()->format('Y-m-d');
        $story = $this->stories->build($saved, false, $hide, $today);
        // Cards and the summary come from the public story, like on the card route.
        $public = $this->stories->build($saved, true, $hide, $today);
        $cards = array_map(static fn (Slide $slide): string => $slide->id, $public->slides);
        $notes = [];

        foreach ($saved->sections() as $section) {
            foreach ($section->notes as $note) {
                $notes[] = $note;
            }
        }

        $page['client'] += [
            // The script puts each slide id in place of "xslide".
            'cardUrl' => route('wrapped.card', ['slide' => 'xslide'] + $query + ($hide->flags() !== [] ? ['hide' => implode(',', $hide->flags())] : [])),
            'cards' => $cards,
            'file' => 'wrapped-'.$run->key(),
        ];

        return $this->respond('wrapped::page', $page + [
            'story' => $story,
            'stale' => ! $current,
            'notes' => array_merge($saved->notes(), $notes),
            'cards' => $cards,
            'summary' => $this->summary->make($public),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(string $view, array $data, int $status = 200): Response
    {
        // Laravel Debugbar injects inline scripts and styles from global
        // middleware, which the page's Content-Security-Policy blocks; its
        // documented switch turns it off for this request only.
        if (app()->bound('debugbar') && is_object($debugbar = app('debugbar')) && method_exists($debugbar, 'disable')) {
            $debugbar->disable();
        }

        return new Response(view($view, $data)->render(), $status, SecurityHeaders::page() + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private function query(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
