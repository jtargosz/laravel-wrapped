<?php

namespace Jtargosz\Wrapped\Support;

use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\InvalidPeriod;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Project\ProjectName;
use Jtargosz\Wrapped\Snapshot\BuildRequest;

/**
 * Turns options (from the command, the page or Filament) into a build
 * request: period, folder, repository, project name and notes.
 */
final class RunFactory
{
    public function __construct(
        private Application $app,
        private PeriodResolver $periods,
        private RepositoryInspector $inspector,
    ) {}

    /**
     * @param  string|null  $path  another folder to summarize (the command's --path)
     *
     * @throws InvalidPeriod for bad dates
     * @throws InvalidArgumentException when the folder does not exist
     */
    public function request(?string $year = null, ?string $from = null, ?string $to = null, ?string $path = null, bool $offline = false, bool $database = true, ?string $connection = null, ?string $probeTls = null): BuildRequest
    {
        $period = $this->periods->resolve($year, $from, $to);
        $config = $this->app->make('config');
        $external = $path !== null && $path !== '';
        $configured = $config->get('wrapped.repository');
        $directory = $external ? (string) $path : (is_string($configured) && $configured !== '' ? $configured : $this->app->basePath());

        if (! is_dir($directory)) {
            throw new InvalidArgumentException(sprintf('The folder %s does not exist.', $directory));
        }

        $directory = realpath($directory) ?: $directory;
        $notes = new Notes;

        if ($period->capped) {
            $notes->add(Note::info('period-capped', sprintf('The period cannot end in the future, so it ends today, %s.', $period->toDate())));
        }

        $repository = $this->inspector->inspect($directory, $notes);

        // Another folder is another app: this app's name and config do not describe it.
        $name = ProjectName::resolve(
            $external ? null : $config->get('wrapped.name'),
            $external ? null : $config->get('app.name'),
            $directory,
        );

        return new BuildRequest($period, $repository, $name, $external, $notes, (array) $config->get('wrapped', []), $offline, $database, $connection, $probeTls);
    }
}
