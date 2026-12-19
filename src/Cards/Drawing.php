<?php

namespace Jtargosz\Wrapped\Cards;

/**
 * The elements of one card. It also keeps the text drawn in each font
 * weight, so the card embeds only the font files it uses. Every text and
 * attribute value is escaped here; attribute names come from the renderer.
 */
final class Drawing
{
    /** @var list<string> */
    private array $elements = [];

    /** @var array<int, string> weight => all text drawn in it */
    private array $texts = [];

    /**
     * @param  array<string, string|int|float>  $attributes
     */
    public function text(float $x, float $y, string $text, float $size, int $weight, string $fill, array $attributes = []): void
    {
        $text = Svg::clean($text);

        if (trim($text) === '') {
            return;
        }

        $this->texts[$weight] = ($this->texts[$weight] ?? '').$text;
        $this->elements[] = sprintf(
            '<text x="%s" y="%s" font-size="%s" font-weight="%d" fill="%s"%s>%s</text>',
            Svg::number($x),
            Svg::number($y),
            Svg::number($size),
            $weight,
            Svg::escape($fill),
            $this->attributes($attributes),
            Svg::escape($text)
        );
    }

    /**
     * One line of parts in different weights and colors that follow each
     * other, such as "Acme Shop · 2026".
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $parts  text, weight, fill
     */
    public function spans(float $x, float $y, float $size, array $parts): void
    {
        $inner = '';

        foreach ($parts as [$text, $weight, $fill]) {
            $text = Svg::clean($text);

            if ($text === '') {
                continue;
            }

            $this->texts[$weight] = ($this->texts[$weight] ?? '').$text;
            $inner .= sprintf('<tspan font-weight="%d" fill="%s">%s</tspan>', $weight, Svg::escape($fill), Svg::escape($text));
        }

        if ($inner !== '') {
            $this->elements[] = sprintf(
                '<text x="%s" y="%s" font-size="%s" xml:space="preserve">%s</text>',
                Svg::number($x),
                Svg::number($y),
                Svg::number($size),
                $inner
            );
        }
    }

    /**
     * @param  array<string, string|int|float>  $attributes
     */
    public function shape(string $name, array $attributes): void
    {
        $this->elements[] = sprintf('<%s%s/>', $name, $this->attributes($attributes));
    }

    public function markup(): string
    {
        return implode("\n", $this->elements);
    }

    /**
     * @return array<int, string>
     */
    public function texts(): array
    {
        $texts = $this->texts;
        ksort($texts);

        return $texts;
    }

    /**
     * @param  array<string, string|int|float>  $attributes
     */
    private function attributes(array $attributes): string
    {
        $markup = '';

        foreach ($attributes as $name => $value) {
            $markup .= sprintf(' %s="%s"', $name, is_string($value) ? Svg::escape($value) : Svg::number((float) $value));
        }

        return $markup;
    }
}
