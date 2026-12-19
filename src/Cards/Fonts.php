<?php

namespace Jtargosz\Wrapped\Cards;

/**
 * Inter (SIL Open Font License 1.1, resources/fonts/inter/OFL.txt) as
 *
 * @font-face rules with the font files inside, so a card looks the same in
 * a README, in the browser and as a PNG. The Latin Extended files are added
 * only when the text needs them.
 */
final class Fonts
{
    public const FAMILY = 'Wrapped Inter';

    public const STACK = "'Wrapped Inter', Inter, system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

    public const WEIGHTS = [400, 700, 900];

    /** Unicode ranges of the @fontsource/inter subsets (package/unicode.json). */
    private const SUBSETS = [
        'latin' => 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD',
        'latin-ext' => 'U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+0304,U+0308,U+0329,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C4,U+2113,U+2C60-2C7F,U+A720-A7FF',
    ];

    /** @var array<string, string> */
    private static array $files = [];

    public function __construct(private ?string $directory = null)
    {
        $this->directory ??= __DIR__.'/../../resources/fonts/inter';
    }

    /**
     * The @font-face rules for $text.
     *
     * @param  list<int>  $weights
     */
    public function css(string $text, array $weights = self::WEIGHTS): string
    {
        $rules = [];

        foreach ($this->subsetsFor($text) as $subset) {
            foreach ($weights as $weight) {
                $rules[] = sprintf(
                    "@font-face{font-family:'%s';font-style:normal;font-weight:%d;src:url(data:font/woff2;base64,%s) format('woff2');unicode-range:%s}",
                    self::FAMILY,
                    $weight,
                    $this->base64($subset, $weight),
                    self::SUBSETS[$subset]
                );
            }
        }

        return implode("\n", $rules);
    }

    /**
     * "latin" always, "latin-ext" when $text has a character from its range,
     * e.g. Polish "ł" or Czech "ř".
     *
     * @return list<string>
     */
    public function subsetsFor(string $text): array
    {
        $subsets = ['latin'];

        foreach (mb_str_split($text) as $character) {
            // An invalid byte gives false, which counts as 0: not Latin Extended.
            if ($this->inLatinExtended((int) mb_ord($character))) {
                $subsets[] = 'latin-ext';

                break;
            }
        }

        return $subsets;
    }

    private function inLatinExtended(int $codePoint): bool
    {
        return ($codePoint >= 0x0100 && $codePoint <= 0x02FF && $codePoint !== 0x0131 && ($codePoint < 0x0152 || $codePoint > 0x0153))
            || ($codePoint >= 0x1D00 && $codePoint <= 0x1DBF)
            || ($codePoint >= 0x1E00 && $codePoint <= 0x1EFF)
            || ($codePoint >= 0x20A0 && $codePoint <= 0x20C4 && $codePoint !== 0x20AC)
            || $codePoint === 0x2020 || $codePoint === 0x2113
            || ($codePoint >= 0x2C60 && $codePoint <= 0x2C7F)
            || ($codePoint >= 0xA720 && $codePoint <= 0xA7FF);
    }

    private function base64(string $subset, int $weight): string
    {
        $path = sprintf('%s/inter-%s-%d-normal.woff2', $this->directory, $subset, $weight);

        return self::$files[$path] ??= base64_encode((string) file_get_contents($path));
    }
}
