<?php

namespace Jtargosz\Wrapped\Report;

use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\Story;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function Termwind\render;
use function Termwind\renderUsing;

/**
 * The story in the terminal: public slides first, then the private ones
 * under "Only for you".
 */
final class ConsoleRenderer
{
    private const SHADES = [' ', '░', '▒', '▓', '█'];

    private const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public function __construct(private bool $unicode = true) {}

    /**
     * @param  callable(string, array<string, string>=): string  $translate
     */
    public function render(Story $story, OutputInterface $output, callable $translate): void
    {
        foreach ($story->publicSlides() as $slide) {
            $this->slide($slide, $output);
        }

        $private = $story->privateSlides();

        if ($private === []) {
            return;
        }

        $output->writeln('');
        renderUsing($output);
        render(sprintf(
            '<div class="mx-2 px-1 bg-yellow-600 text-black font-bold">%s</div>',
            htmlspecialchars($translate('console.only_for_you'))
        ));
        $output->writeln('  <fg=gray>'.$this->text($translate('console.only_for_you_hint')).'</>');

        foreach ($private as $slide) {
            $this->slide($slide, $output);
        }
    }

    private function slide(Slide $slide, OutputInterface $output): void
    {
        $output->writeln('');

        if ($slide->layout === 'intro') {
            renderUsing($output);
            render(sprintf(
                '<div class="mx-2 px-1 bg-green-600 text-white font-bold">%s</div>',
                htmlspecialchars($this->plain($slide->title))
            ));

            foreach ($slide->lines as $line) {
                $output->writeln('  <fg=gray>'.$this->text($line).'</>');
            }

            return;
        }

        $output->writeln(sprintf('  <fg=green>%s</> <options=bold>%s</>', $this->plain('●'), $this->text($slide->title)));

        foreach ($slide->lines as $line) {
            $output->writeln('    '.$this->text($line));
        }

        if ($slide->layout === 'heatmap' && is_array($slide->values['heatmap'] ?? null)) {
            $this->heatmap($slide->values['heatmap'], $output);
        }
    }

    /**
     * Seven rows, one per weekday, of 24 hours shaded by commit count.
     *
     * @param  array<int, mixed>  $heatmap
     */
    private function heatmap(array $heatmap, OutputInterface $output): void
    {
        $max = 0;

        foreach ($heatmap as $hours) {
            $max = max($max, ...array_map('intval', (array) $hours));
        }

        if ($max === 0) {
            return;
        }

        $output->writeln('');
        $output->writeln('    <fg=gray>     0     6     12    18   23</>');

        foreach (array_values($heatmap) as $day => $hours) {
            $row = '';

            foreach (array_values((array) $hours) as $count) {
                $level = (int) $count === 0 ? 0 : 1 + (int) floor(((int) $count - 1) / $max * 4);
                $row .= self::SHADES[min(4, $level)];
            }

            $output->writeln(sprintf('    <fg=gray>%s</>  <fg=green>%s</>', self::WEEKDAYS[$day] ?? '', $this->plain($row)));
        }
    }

    /**
     * Text from the story, escaped for the console formatter.
     */
    private function text(string $text): string
    {
        return OutputFormatter::escape($this->plain($text));
    }

    private function plain(string $text): string
    {
        return $this->unicode ? $text : Terminal::ascii($text);
    }
}
