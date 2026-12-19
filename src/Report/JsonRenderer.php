<?php

namespace Jtargosz\Wrapped\Report;

use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\Story;

/**
 * The story as JSON (resources/schema/story-v1.schema.json). A public story
 * carries only public slides; a private one also the raw section data and
 * notes, for agents and tools.
 */
final class JsonRenderer
{
    public function render(Story $story, Snapshot $snapshot): string
    {
        $data = [
            'schemaVersion' => Story::SCHEMA_VERSION,
            'public' => $story->public,
            'meta' => $story->meta,
            'slides' => array_map(static fn (Slide $slide): array => $slide->toArray(), $story->slides),
            'badges' => $story->badges,
        ];

        if (! $story->public) {
            $data['notes'] = $this->notes($snapshot);
            $data['sections'] = array_map(static fn (SectionResult $result): array => [
                'status' => $result->status->value,
                'error' => $result->error,
                'notes' => $result->notes,
                'data' => $result->data,
            ], $snapshot->sections());
        }

        return json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        )."\n";
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function notes(Snapshot $snapshot): array
    {
        $notes = $snapshot->notes();

        foreach ($snapshot->sections() as $id => $section) {
            foreach ($section->notes as $note) {
                $notes[] = $note + ['section' => $id];
            }
        }

        return $notes;
    }
}
