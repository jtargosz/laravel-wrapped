<?php

namespace Jtargosz\Wrapped\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Period\InvalidPeriod;
use Jtargosz\Wrapped\Period\Period;
use Jtargosz\Wrapped\Report\AgentReport;
use Jtargosz\Wrapped\Report\ConsoleRenderer;
use Jtargosz\Wrapped\Report\JsonRenderer;
use Jtargosz\Wrapped\Report\MarkdownRenderer;
use Jtargosz\Wrapped\Report\Terminal;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Snapshot\SnapshotBuilder;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\RunFactory;
use Jtargosz\Wrapped\Wrapped;
use LogicException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Exit codes: 0 OK (also when there is no history, which is explained in a
 * note), 2 bad options or a failure of the whole tool.
 */
class WrappedCommand extends Command
{
    private const FORMATS = ['console', 'json', 'agent', 'markdown'];

    /** The fictional clinic of --demo, relative to the package. */
    private const DEMO = 'resources/demo/snapshot.json';

    /** @var string */
    protected $signature = 'wrapped
        {--year= : The year to summarize, for example 2026 (default: this year, or last year until 15 January)}
        {--from= : First day of a custom period, YYYY-MM-DD}
        {--to= : Last day of a custom period, YYYY-MM-DD (default: today)}
        {--path= : Summarize the Git repository in this folder instead of this app}
        {--only= : Build only these sections, comma-separated}
        {--fresh : Read everything again instead of reusing the saved snapshot}
        {--offline : Do not ask Packagist or OSV.dev about advisories; use answers saved before}
        {--no-db : Do not read the database (encryption coverage counts rows)}
        {--connection= : The database connection to read, instead of the default one}
        {--probe-tls= : Check whether this HTTPS address accepts hybrid post-quantum TLS (X25519MLKEM768); needs openssl 3.5+}
        {--format=console : Output format: console, json, agent (a fix list for AI agents) or markdown (the public summary)}
        {--public : Only what is safe to share: no private slides, notes or raw data}
        {--hide= : Hide more, comma-separated: name, people, files, numbers}
        {--output= : Write the report to this file instead of the terminal}
        {--cards= : Write a share card (SVG) of every public slide into this folder and print a README snippet}
        {--card-format=og : Card size: og (1200x630, for a README), square (1080x1080), story (1080x1920) or all}
        {--demo : Show the year of Acme Health, a fictional clinic, without reading Git, the database or the network}';

    /** @var string */
    protected $description = 'Your project\'s year in review: activity, Laravel upgrades and a security recap';

    public function handle(
        RunFactory $runs,
        SnapshotBuilder $builder,
        SnapshotStore $store,
        StoryBuilder $stories,
        CardRenderer $cards,
        Clock $clock,
    ): int {
        self::raiseMemoryLimit();

        try {
            $hide = Hide::parse($this->stringOption('hide'));
        } catch (InvalidArgumentException $e) {
            return $this->invalid($e->getMessage());
        }

        $format = strtolower($this->stringOption('format') ?? 'console');

        if (! in_array($format, self::FORMATS, true)) {
            return $this->invalid(sprintf('Unknown --format "%s". Use one of: %s.', $format, implode(', ', self::FORMATS)));
        }

        $cardsDirectory = $this->stringOption('cards');
        $cardFormat = strtolower($this->stringOption('card-format') ?? CardFormat::Og->value);
        $cardFormats = $cardFormat === 'all' ? CardFormat::cases() : array_filter([CardFormat::tryFrom($cardFormat)]);

        if ($cardFormats === []) {
            return $this->invalid(sprintf('Unknown --card-format "%s". Use one of: %s, all.', $cardFormat, implode(', ', CardFormat::values())));
        }

        $outputFile = $this->stringOption('output');
        $public = (bool) $this->option('public');
        $interactive = $format === 'console' && $outputFile === null;
        $unicode = Terminal::supportsUnicode();
        $demo = (bool) $this->option('demo');
        $root = $this->laravel->basePath();
        $external = false;

        if ($format === 'agent' && $public) {
            return $this->invalid($this->t('console.agent_public'));
        }

        if ($demo) {
            $snapshot = $this->demoSnapshot();

            if ($snapshot === null) {
                return $this->invalid($this->t('console.demo_missing', ['path' => self::DEMO]));
            }

            // The demo is a fixed day, so ages and "days open" do not drift.
            $today = substr((string) ($snapshot->meta['generatedAt'] ?? ''), 0, 10);

            if ($interactive) {
                $this->renderDemoHeader($snapshot, $hide, $unicode);
            }
        } else {
            $only = $this->listOption('only');
            $unknown = $only === null ? [] : array_values(array_diff($only, $builder->ids()));

            if ($unknown !== []) {
                return $this->invalid(sprintf('Unknown section: %s. Valid sections: %s.', implode(', ', $unknown), implode(', ', $builder->ids())));
            }

            try {
                $request = $runs->request(
                    $this->stringOption('year'),
                    $this->stringOption('from'),
                    $this->stringOption('to'),
                    $this->stringOption('path'),
                    (bool) $this->option('offline'),
                    ! $this->option('no-db'),
                    $this->stringOption('connection'),
                    $this->stringOption('probe-tls'),
                );
            } catch (InvalidPeriod|InvalidArgumentException $e) {
                return $this->invalid($e->getMessage());
            }

            $repository = $request->repository;
            $external = $request->external;
            $root = $external ? ($repository->root ?? $repository->directory) : $root;

            if ($interactive) {
                $this->renderHeader($hide->has(Hide::NAME) ? null : $request->projectName, $request->period, $repository, $public ? [] : $request->notes->all(), $unicode);
            }

            try {
                $snapshot = $builder->build($request, $only, (bool) $this->option('fresh'), null, null, $interactive ? $this->task(...) : null);
            } catch (Throwable $e) {
                return $this->invalid(sprintf('Laravel Wrapped failed: %s: %s', get_class($e), $e->getMessage()));
            }

            $today = $clock->now()->format('Y-m-d');
        }

        // Markdown is the public summary, with or without --public.
        $publicStory = $public || $format === 'markdown';

        try {
            $story = $stories->build($snapshot, $publicStory, $hide, $today);
        } catch (Throwable $e) {
            return $this->invalid(sprintf('Laravel Wrapped failed: %s: %s', get_class($e), $e->getMessage()));
        }

        if ($cardsDirectory !== null) {
            // Cards always come from the public story, with or without --public.
            $cardStory = $publicStory ? $story : $stories->build($snapshot, true, $hide, $today);
            $written = $this->writeCards($cards, $cardStory, $cardsDirectory, $cardFormats);

            if ($written === null) {
                return $this->invalid(sprintf('Could not write the cards to %s.', $cardsDirectory));
            }

            // JSON, Markdown and the agent report on stdout stay clean: the snippet goes to stderr then.
            $this->renderCards(
                $cards,
                $cardStory,
                $written,
                $cardsDirectory,
                $root,
                $cardFormats,
                $format !== 'console' && $outputFile === null ? $this->output->getErrorStyle() : $this->output,
            );

            if ($format === 'console' && $outputFile === null) {
                return self::SUCCESS;
            }
        }

        if ($outputFile !== null) {
            if (! $this->writeFile($outputFile, $this->report($format, $story, $snapshot, $public))) {
                return $this->invalid(sprintf('Could not write the report to %s.', $outputFile));
            }

            $this->line(sprintf('Report written to %s.', $outputFile));

            return self::SUCCESS;
        }

        if ($format !== 'console') {
            $this->output->write($this->report($format, $story, $snapshot, $public), false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->renderStory($story, $snapshot, $public, $this->output, $unicode);
        $this->newLine();

        if ($demo) {
            $this->line('  <fg=gray>'.$this->escape($this->t('console.demo')).'</>');
        } else {
            $this->line('  <fg=gray>'.$this->escape($this->t('console.saved', ['path' => $store->path($snapshot->key)])).'</>');

            if (! $external && $this->laravel->make('config')->get('wrapped.page.enabled', true) && $this->laravel->bound('url')) {
                $this->line('  '.$this->escape($this->t('console.open', ['url' => url((string) $this->laravel->make('config')->get('wrapped.page.path', 'wrapped'))])));
            }
        }

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * The report in one of the file formats; console is the plain text of
     * the terminal story.
     */
    private function report(string $format, Story $story, Snapshot $snapshot, bool $public): string
    {
        return match ($format) {
            'json' => (new JsonRenderer)->render($story, $snapshot),
            'agent' => (new AgentReport($this->laravel->make('translator')))->render($story, $snapshot),
            'markdown' => (new MarkdownRenderer((bool) $this->laravel->make('config')->get('wrapped.cards.branding', true)))->render($story),
            default => $this->plainText($story, $snapshot, $public),
        };
    }

    /**
     * The saved year of Acme Health, a fictional clinic. Nothing is read
     * from Git, the database or the network, and nothing is saved.
     */
    private function demoSnapshot(): ?Snapshot
    {
        $path = __DIR__.'/../../'.self::DEMO;
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $snapshot = is_array($data) ? Snapshot::fromArray($data) : null;

        if ($snapshot === null) {
            return null;
        }

        // The version that shows the demo, not the one that wrote it.
        return new Snapshot(
            $snapshot->key,
            $snapshot->fingerprint,
            ['tool' => ['name' => Wrapped::PACKAGE, 'version' => Wrapped::version()]] + $snapshot->meta,
            $snapshot->sections(),
            $snapshot->notes(),
        );
    }

    private function renderDemoHeader(Snapshot $snapshot, Hide $hide, bool $unicode): void
    {
        $period = is_array($snapshot->meta['period'] ?? null) ? $snapshot->meta['period'] : [];
        $range = Format::range((string) ($period['from'] ?? ''), (string) ($period['to'] ?? ''));

        $this->newLine();
        $this->line(sprintf('  <options=bold>Laravel Wrapped</> %s  <fg=gray>%s</>  Laravel %s', $this->escape(Wrapped::version()), $unicode ? '·' : '-', $this->escape($this->laravel->version())));
        $this->newLine();

        if (! $hide->has(Hide::NAME)) {
            $this->row('Project', $this->escape((string) ($snapshot->meta['project'] ?? '')));
        }

        $this->row('Period', sprintf('%s <fg=gray>(%s)</>', $this->escape((string) ($period['label'] ?? '')), $this->escape($unicode ? $range : Terminal::ascii($range))));
        $this->row('Data', '<fg=yellow>'.$this->escape($this->t('console.demo_data')).'</>');
        $this->newLine();
    }

    /**
     * A full run of a large repository (Firefly III: 2,300 commits a year,
     * 1,700 PHP files) needs about 130 MB, just over PHP's default 128 MB.
     * Like Composer, the command raises a lower limit; a higher one, or no
     * limit, stays. The page builds one section per request and needs less.
     */
    public static function raiseMemoryLimit(string $to = '512M'): void
    {
        $current = self::bytes((string) ini_get('memory_limit'));

        if ($current !== -1 && $current < self::bytes($to)) {
            @ini_set('memory_limit', $to);
        }
    }

    /**
     * "128M" as bytes; -1 for no limit.
     */
    private static function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Runs one section inside a console task line: "Reading commits ... DONE".
     *
     * @param  callable(): SectionResult  $run
     */
    private function task(string $id, callable $run): SectionResult
    {
        $result = null;
        $label = $this->t('console.reading.'.$id);

        $this->components->task($label === 'console.reading.'.$id ? $id : $label, static function () use ($run, &$result): bool {
            $result = $run();

            return $result->status !== SectionStatus::Error;
        });

        return $result ?? throw new LogicException('The section did not run.');
    }

    private function renderStory(Story $story, Snapshot $snapshot, bool $public, OutputInterface $output, bool $unicode): void
    {
        (new ConsoleRenderer($unicode))->render($story, $output, $this->t(...));

        foreach ($snapshot->sections() as $id => $section) {
            if ($section->status === SectionStatus::Error) {
                $output->writeln('');
                $output->writeln('  <fg=red>'.$this->escape($this->t('console.failed', ['section' => $id, 'error' => (string) $section->error])).'</>');
            }
        }

        if ($public) {
            return;
        }

        $notes = [];

        foreach ($snapshot->sections() as $section) {
            foreach ($section->notes as $note) {
                if (! in_array($note['code'], ['no-history', 'no-commits-in-period'], true)) {
                    $notes[] = new Note($note['code'], $note['level'], $note['message'], $note['hint']);
                }
            }
        }

        if ($notes !== []) {
            $this->renderNotes($notes, $output, $unicode);
        }
    }

    /**
     * Writes {slide}-{format}.svg for every slide of the public story.
     *
     * @param  list<CardFormat>  $formats
     * @return list<string>|null the file names, or null when one could not be written
     */
    private function writeCards(CardRenderer $cards, Story $story, string $directory, array $formats): ?array
    {
        $written = [];

        foreach ($story->slides as $slide) {
            foreach ($formats as $format) {
                $name = CardRenderer::fileName($slide->id, $format);

                if (! $this->writeFile(rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name, $cards->render($story, $slide, $format))) {
                    return null;
                }

                $written[] = $name;
            }
        }

        return $written;
    }

    /**
     * "15 cards written to docs/wrapped." and a README snippet with the
     * best cards: two rows of two, or one row of three stories.
     *
     * @param  list<string>  $written
     * @param  list<CardFormat>  $formats
     * @param  string  $root  where the README is: the app, or the repository given with --path
     */
    private function renderCards(CardRenderer $cards, Story $story, array $written, string $directory, string $root, array $formats, OutputInterface $output): void
    {
        $format = in_array(CardFormat::Og, $formats, true) ? CardFormat::Og : $formats[0];
        $tall = $format === CardFormat::Story;
        $folder = $this->readmePath($directory, $root);
        $highlights = [];

        foreach (CardRenderer::HIGHLIGHTS as $id) {
            $slide = $story->slide($id);

            if ($slide !== null && count($highlights) < ($tall ? 3 : 4)) {
                $highlights[] = $slide;
            }
        }

        $period = is_array($story->meta['period'] ?? null) ? (string) ($story->meta['period']['label'] ?? '') : '';
        $snippet = ['<!-- Laravel Wrapped: '.str_replace('--', '-', $period).' -->', '<p align="center">'];

        foreach ($highlights as $slide) {
            $snippet[] = sprintf(
                '  <img src="%s" alt="%s" width="%s">',
                htmlspecialchars($folder.'/'.CardRenderer::fileName($slide->id, $format), ENT_QUOTES),
                htmlspecialchars($cards->describe($slide), ENT_QUOTES),
                $tall ? '32%' : '48%'
            );
        }

        $snippet[] = '</p>';

        if ($this->laravel->make('config')->get('wrapped.cards.branding', true)) {
            $snippet[] = sprintf('<p align="center"><sub>Made with <a href="%s">Laravel Wrapped</a></sub></p>', Wrapped::REPOSITORY_URL);
        }

        $output->writeln('');
        $output->writeln('  '.$this->escape(trans_choice('wrapped::story.cards.written', count($written), ['n' => (string) count($written), 'path' => $directory])));
        $output->writeln('');
        $output->writeln('  '.$this->escape($this->t('cards.readme')));
        $output->writeln('');

        // Raw, so the tags reach the terminal as they are and can be pasted.
        foreach ($snippet as $line) {
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        $output->writeln('');
    }

    /**
     * The cards folder as a README link: relative to the app (or to the
     * repository with --path) when it is inside it.
     */
    private function readmePath(string $directory, string $root): string
    {
        $base = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/').'/';
        $real = realpath($directory);

        if ($real !== false && str_starts_with(str_replace('\\', '/', $real).'/', $base)) {
            $relative = substr(str_replace('\\', '/', $real).'/', strlen($base), -1);

            return $relative === '' ? '.' : $relative;
        }

        return (string) preg_replace('#^\./#', '', rtrim(str_replace('\\', '/', $directory), '/'));
    }

    private function plainText(Story $story, Snapshot $snapshot, bool $public): string
    {
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        $this->renderStory($story, $snapshot, $public, $buffer, true);

        return ltrim($buffer->fetch(), "\n");
    }

    /**
     * @param  list<Note>  $notes
     */
    private function renderHeader(?string $name, Period $period, RepositoryInfo $repository, array $notes, bool $unicode): void
    {
        $dot = $unicode ? '·' : '-';

        $this->newLine();
        $this->line(sprintf(
            '  <options=bold>Laravel Wrapped</> %s  <fg=gray>%s</>  Laravel %s  <fg=gray>%s</>  PHP %s',
            $this->escape(Wrapped::version()),
            $dot,
            $this->escape($this->laravel->version()),
            $dot,
            PHP_VERSION
        ));
        $this->newLine();

        if ($name !== null) {
            $this->row('Project', $this->escape($name));
        }

        $range = $unicode ? $period->rangeLabel() : Terminal::ascii($period->rangeLabel());
        $this->row('Period', sprintf('%s <fg=gray>(%s)</>', $this->escape($period->label()), $this->escape($range)));

        if ($repository->root !== null) {
            $where = $repository->head !== null
                ? sprintf('%s @ %s', $repository->branch ?? 'detached HEAD', $repository->shortHead())
                : ($repository->branch ?? 'no commits');

            $this->row('Repository', sprintf('%s <fg=gray>(%s)</>', $this->escape($repository->root), $this->escape($where)));

            if ($repository->prefix !== '') {
                $this->row('', sprintf('<fg=gray>app in %s</>', $this->escape($repository->prefix)));
            }
        } else {
            $this->row('Repository', '<fg=gray>none</>');
        }

        $this->renderNotes($notes, $this->output, $unicode);
        $this->newLine();
    }

    /**
     * @param  list<Note>  $notes
     */
    private function renderNotes(array $notes, OutputInterface $output, bool $unicode): void
    {
        if ($notes === []) {
            return;
        }

        $output->writeln('');
        $output->writeln('  <options=bold>'.$this->escape($this->t('console.notes')).'</>');

        foreach ($notes as $note) {
            $marker = $note->level === Note::WARNING ? '<fg=yellow>!</>' : '<fg=gray>i</>';
            $message = $unicode ? $note->message : Terminal::ascii($note->message);
            $output->writeln(sprintf('  %s %s', $marker, $this->escape($message)));

            if ($note->hint !== null) {
                $output->writeln(sprintf('    <fg=gray>%s</>', $this->escape($note->hint)));
            }
        }
    }

    private function row(string $label, string $value): void
    {
        $this->line(sprintf('  <fg=gray>%s</> %s', str_pad($label, 11), $value));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        $line = trans('wrapped::story.'.$key, $replace);

        return is_string($line) ? $line : $key;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return list<string>|null null when the option was not given
     */
    private function listOption(string $name): ?array
    {
        $value = $this->stringOption($name);

        if ($value === null) {
            return null;
        }

        $items = array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '');

        return array_values(array_unique($items));
    }

    private function writeFile(string $path, string $contents): bool
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            return false;
        }

        return @file_put_contents($path, $contents) !== false;
    }

    private function escape(string $text): string
    {
        return OutputFormatter::escape($text);
    }

    private function invalid(string $message): int
    {
        $this->output->getErrorStyle()->writeln('<error>'.OutputFormatter::escape($message).'</error>');

        return self::INVALID;
    }
}
