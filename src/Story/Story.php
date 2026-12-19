<?php

namespace Jtargosz\Wrapped\Story;

/**
 * The slides built from a snapshot. A public story has no private slide;
 * a private one also has the slides "only for you".
 */
final class Story
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param  list<Slide>  $slides
     * @param  list<array{id: string, name: string, text: string}>  $badges
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly bool $public,
        public readonly array $slides,
        public readonly array $badges,
        public readonly array $meta,
    ) {}

    /**
     * @return list<Slide>
     */
    public function publicSlides(): array
    {
        return array_values(array_filter($this->slides, static fn (Slide $slide): bool => $slide->isPublic()));
    }

    /**
     * @return list<Slide>
     */
    public function privateSlides(): array
    {
        return array_values(array_filter($this->slides, static fn (Slide $slide): bool => ! $slide->isPublic()));
    }

    /**
     * The order for the player: the private slides come before the outro,
     * so the story still ends with it.
     *
     * @return list<Slide>
     */
    public function playOrder(): array
    {
        $outro = $this->slide('outro');
        $rest = array_values(array_filter($this->slides, static fn (Slide $slide): bool => $slide->id !== 'outro'));
        $public = array_values(array_filter($rest, static fn (Slide $slide): bool => $slide->isPublic()));
        $private = array_values(array_filter($rest, static fn (Slide $slide): bool => ! $slide->isPublic()));

        return $outro === null ? [...$public, ...$private] : [...$public, ...$private, $outro];
    }

    public function slide(string $id): ?Slide
    {
        foreach ($this->slides as $slide) {
            if ($slide->id === $id) {
                return $slide;
            }
        }

        return null;
    }
}
