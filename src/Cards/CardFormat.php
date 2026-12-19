<?php

namespace Jtargosz\Wrapped\Cards;

/**
 * The card sizes: a phone story, a square post and a link preview.
 */
enum CardFormat: string
{
    case Story = 'story';
    case Square = 'square';
    case Og = 'og';

    public function width(): int
    {
        return match ($this) {
            self::Story, self::Square => 1080,
            self::Og => 1200,
        };
    }

    public function height(): int
    {
        return match ($this) {
            self::Story => 1920,
            self::Square => 1080,
            self::Og => 630,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Story => 'Story 1080×1920',
            self::Square => 'Square 1080×1080',
            self::Og => 'Link preview 1200×630',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $format): string => $format->value, self::cases());
    }
}
