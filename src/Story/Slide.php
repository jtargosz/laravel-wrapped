<?php

namespace Jtargosz\Wrapped\Story;

/**
 * One slide of the story. Lines are final text; values are the same facts
 * as data, for the page, the cards and JSON. The headline is the big
 * number or word a slide is about ("220", "14 days", "38%").
 */
final class Slide
{
    public const PUBLIC = 'public';

    public const PRIVATE = 'private';

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        public readonly string $id,
        public readonly string $layout,
        public readonly string $visibility,
        public readonly string $title,
        public readonly array $lines,
        public readonly array $values = [],
        public readonly ?string $headline = null,
    ) {}

    public function isPublic(): bool
    {
        return $this->visibility === self::PUBLIC;
    }

    public function withHeadline(string $headline): self
    {
        return new self($this->id, $this->layout, $this->visibility, $this->title, $this->lines, $this->values, $headline);
    }

    /**
     * @return array{id: string, layout: string, visibility: string, title: string, headline: string|null, lines: list<string>, values: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'layout' => $this->layout,
            'visibility' => $this->visibility,
            'title' => $this->title,
            'headline' => $this->headline,
            'lines' => $this->lines,
            'values' => $this->values,
        ];
    }
}
