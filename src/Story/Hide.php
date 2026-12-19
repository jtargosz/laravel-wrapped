<?php

namespace Jtargosz\Wrapped\Story;

use InvalidArgumentException;

/**
 * What the reader asked to hide with --hide (or the page toggles). Hiding
 * never makes a private fact public; it only takes more out.
 */
final class Hide
{
    public const NAME = 'name';

    public const PEOPLE = 'people';

    public const FILES = 'files';

    public const NUMBERS = 'numbers';

    public const ALL = [self::NAME, self::PEOPLE, self::FILES, self::NUMBERS];

    /**
     * @param  list<string>  $flags
     */
    public function __construct(private array $flags = []) {}

    /**
     * @throws InvalidArgumentException for an unknown flag
     */
    public static function parse(?string $value): self
    {
        if ($value === null || trim($value) === '') {
            return new self;
        }

        $flags = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($value))))));
        $unknown = array_diff($flags, self::ALL);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown --hide value: %s. Use any of: %s.',
                implode(', ', $unknown),
                implode(', ', self::ALL)
            ));
        }

        return new self($flags);
    }

    public function has(string $flag): bool
    {
        return in_array($flag, $this->flags, true);
    }

    /**
     * @return list<string>
     */
    public function flags(): array
    {
        return $this->flags;
    }
}
