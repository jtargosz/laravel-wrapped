<?php

namespace Jtargosz\Wrapped\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Http\SecurityHeaders;
use Jtargosz\Wrapped\Period\InvalidPeriod;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Support\RunFactory;

/**
 * One share card as SVG, from the saved snapshot. Cards are drawn from
 * the public story, so a private slide is not found at all.
 */
final class CardController
{
    public function __construct(
        private RunFactory $runs,
        private SnapshotStore $store,
        private StoryBuilder $stories,
        private CardRenderer $cards,
        private Clock $clock,
    ) {}

    public function show(Request $request, string $slide): Response
    {
        if (Gate::denies('viewWrapped')) {
            abort(403);
        }

        $format = CardFormat::tryFrom($this->query($request, 'format') ?? CardFormat::Og->value);

        if ($format === null) {
            return $this->problem(sprintf('Unknown format. Use one of: %s.', implode(', ', CardFormat::values())));
        }

        try {
            $run = $this->runs->request($this->query($request, 'year'), $this->query($request, 'from'), $this->query($request, 'to'));
            $hide = Hide::parse($this->query($request, 'hide'));
        } catch (InvalidPeriod|InvalidArgumentException $e) {
            return $this->problem($e->getMessage());
        }

        $snapshot = $this->store->load($run->key());
        $story = $snapshot === null ? null : $this->stories->build($snapshot, true, $hide, $this->clock->now()->format('Y-m-d'));
        $card = $story?->slide($slide);

        if ($story === null || $card === null) {
            abort(404);
        }

        return new Response($this->cards->render($story, $card, $format), 200, SecurityHeaders::card() + [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Content-Disposition' => sprintf('inline; filename="%s"', CardRenderer::fileName($card->id, $format)),
        ]);
    }

    private function problem(string $message): Response
    {
        return new Response($message, 422, SecurityHeaders::card() + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function query(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
