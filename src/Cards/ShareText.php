<?php

namespace Jtargosz\Wrapped\Cards;

use Illuminate\Contracts\Translation\Translator;
use InvalidArgumentException;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Wrapped;

/**
 * The text behind "Copy summary": the year's main facts in one post that
 * fits on X (280 characters), with #LaravelWrapped. Like the cards, it is
 * made from a public story only.
 */
final class ShareText
{
    public const LIMIT = 280;

    /** Slides whose first line goes into the summary, best first. */
    private const FACTS = ['commits', 'laravel', 'ai', 'tests', 'streak', 'todos', 'lines', 'bots', 'birthday'];

    public function __construct(
        private Translator $translator,
        private bool $branding = true,
    ) {}

    /**
     * @throws InvalidArgumentException for a private story
     */
    public function make(Story $story): string
    {
        if (! $story->public) {
            throw new InvalidArgumentException('The summary is made from a public story only.');
        }

        $tail = ' '.$this->t('hashtag').($this->branding ? ' '.Wrapped::REPOSITORY_URL : '');
        $text = rtrim($story->slide('intro')->title ?? $this->t('brand'), ' .:').':';
        $facts = [];

        foreach (self::FACTS as $id) {
            $line = $story->slide($id)?->lines[0] ?? null;

            if (is_string($line) && trim($line) !== '') {
                $facts[] = trim($line);
            }
        }

        if ($story->slide('badges') !== null && $story->badges !== []) {
            $facts[] = $this->t('summary_badges', ['list' => implode(', ', array_column($story->badges, 'name'))]);
        }

        // A fact that does not fit is skipped; a shorter one after it may.
        foreach ($facts as $fact) {
            if (mb_strlen($text.' '.$fact.$tail) <= self::LIMIT) {
                $text .= ' '.$fact;
            }
        }

        return $text.$tail;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        $line = $this->translator->get('wrapped::story.cards.'.$key, $replace);

        return is_string($line) ? $line : $key;
    }
}
