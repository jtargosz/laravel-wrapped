<?php

namespace Jtargosz\Wrapped\Report;

use InvalidArgumentException;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Wrapped;

/**
 * The public story as Markdown (--format=markdown), for a blog post,
 * release notes or a client. Every text is escaped: names from the
 * repository must not turn into links, HTML or headings.
 */
final class MarkdownRenderer
{
    public function __construct(private bool $branding = true) {}

    /**
     * @throws InvalidArgumentException for a private story: some of its
     *                                  public slides carry private details, such as the subject of the
     *                                  biggest commit
     */
    public function render(Story $story): string
    {
        if (! $story->public) {
            throw new InvalidArgumentException('Markdown is the public summary: build the story with $public = true.');
        }

        $out = [];

        foreach ($story->publicSlides() as $slide) {
            if ($slide->layout === 'intro') {
                array_push($out, '# '.$this->escape($slide->title), '');

                foreach ($slide->lines as $line) {
                    array_push($out, '_'.$this->escape($line).'_', '');
                }

                continue;
            }

            if ($slide->id === 'outro') {
                continue;
            }

            array_push($out, '## '.$this->escape($slide->title), '');
            array_push($out, ...$this->lines($slide), ...['']);
        }

        if ($this->branding) {
            $out[] = sprintf('<sub>Made with [Laravel Wrapped](%s)</sub>', Wrapped::REPOSITORY_URL);
        }

        return rtrim(implode("\n", $out))."\n";
    }

    /**
     * @return list<string>
     */
    private function lines(Slide $slide): array
    {
        if ($slide->layout === 'badges' && is_array($slide->values['badges'] ?? null)) {
            return array_map(fn (array $badge): string => sprintf('- **%s**: %s', $this->escape((string) $badge['name']), $this->escape((string) $badge['text'])), $slide->values['badges']);
        }

        return array_map(fn (string $line): string => '- '.$this->escape($line), $slide->lines);
    }

    /**
     * One line of plain text: Markdown and HTML characters are escaped
     * with a backslash, which CommonMark and GitHub accept for any ASCII
     * punctuation.
     */
    private function escape(string $text): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));

        return (string) preg_replace('/([\\\\`*_\[\]<>|~#!])/', '\\\\$1', $text);
    }
}
