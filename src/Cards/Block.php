<?php

namespace Jtargosz\Wrapped\Cards;

use Closure;

/**
 * A part of a card's body with a known height: a title, a headline, lines
 * of text, a chart. The renderer stacks the blocks and centers them.
 */
final class Block
{
    /**
     * @param  Closure(float): void  $draw  draws the block with its top edge at the given y
     * @param  float  $gap  space below the block
     */
    public function __construct(
        public readonly float $height,
        private Closure $draw,
        public readonly float $gap = 0.0,
    ) {}

    public function draw(float $top): void
    {
        ($this->draw)($top);
    }
}
