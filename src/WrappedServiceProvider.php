<?php

namespace Jtargosz\Wrapped;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Cards\ShareText;
use Jtargosz\Wrapped\Code\RevisionCode;
use Jtargosz\Wrapped\Code\RevisionTree;
use Jtargosz\Wrapped\Console\WrappedCommand;
use Jtargosz\Wrapped\Dependencies\LockHistory;
use Jtargosz\Wrapped\Git\Automation;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Secrets\SecretRules;
use Jtargosz\Wrapped\Sections\SectionRegistry;
use Jtargosz\Wrapped\Security\SupportPolicy;
use Jtargosz\Wrapped\Sensitive\ModelReader;
use Jtargosz\Wrapped\Sensitive\SchemaReader;
use Jtargosz\Wrapped\Sensitive\SensitiveFields;
use Jtargosz\Wrapped\Snapshot\SnapshotBuilder;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\ApiCache;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Support\SystemClock;

class WrappedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/wrapped.php', 'wrapped');

        $this->app->singleton(Clock::class, SystemClock::class);

        $this->app->singleton(Git::class, static function (Application $app): Git {
            $config = $app->make('config');
            $binary = $config->get('wrapped.git.binary');
            $timeout = $config->get('wrapped.git.timeout');

            return new Git(
                is_string($binary) && $binary !== '' ? $binary : 'git',
                [],
                is_numeric($timeout) && $timeout > 0 ? (float) $timeout : 120.0,
            );
        });

        $this->app->singleton(Automation::class, static fn (): Automation => Automation::fromFile());

        // Shared caches: several sections read the same lock file history.
        $this->app->singleton(PeriodRevisions::class);
        $this->app->singleton(LockHistory::class);

        $this->app->bind(StoryBuilder::class, static fn (Application $app): StoryBuilder => StoryBuilder::make($app->make('translator')));

        $this->app->bind(CardRenderer::class, static fn (Application $app): CardRenderer => CardRenderer::make(
            $app->make('translator'),
            (bool) $app->make('config')->get('wrapped.cards.branding', true),
        ));

        $this->app->bind(ShareText::class, static fn (Application $app): ShareText => new ShareText(
            $app->make('translator'),
            (bool) $app->make('config')->get('wrapped.cards.branding', true),
        ));

        $this->app->bind(SnapshotStore::class, static fn (Application $app): SnapshotStore => new SnapshotStore(
            $app->storagePath('app'.DIRECTORY_SEPARATOR.'wrapped')
        ));

        // Next to the snapshots, under their .gitignore.
        $this->app->bind(ApiCache::class, static fn (Application $app): ApiCache => new ApiCache(
            $app->make(SnapshotStore::class)->directory().DIRECTORY_SEPARATOR.'cache'
        ));

        $this->app->singleton(SupportPolicy::class, static fn (): SupportPolicy => SupportPolicy::fromFile());
        $this->app->singleton(SecretRules::class, static fn (): SecretRules => SecretRules::fromFiles());
        // Keeps the findings of each file by blob id for the whole run.
        $this->app->singleton(RevisionCode::class);
        $this->app->singleton(RevisionTree::class);
        $this->app->singleton(SchemaReader::class);
        $this->app->singleton(ModelReader::class);
        $this->app->singleton(SensitiveFields::class, static fn (): SensitiveFields => SensitiveFields::fromFile());

        $this->app->bind(SnapshotBuilder::class, static fn (Application $app): SnapshotBuilder => new SnapshotBuilder(
            array_map(static fn (string $class) => $app->make($class), SectionRegistry::CLASSES),
            $app->make(SnapshotStore::class),
            $app->make(Clock::class),
            $app->version(),
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'wrapped');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'wrapped');

        if ($this->app->make('config')->get('wrapped.page.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }

        // After the app's own providers, so a gate defined there wins.
        $this->app->booted(static function (Application $app): void {
            $gate = $app->make(GateContract::class);

            if (! $gate->has('viewWrapped')) {
                $gate->define('viewWrapped', static fn ($user = null): bool => $app->environment('local'));
            }
        });

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/wrapped.php' => $this->app->configPath('wrapped.php'),
        ], 'wrapped-config');

        $this->commands([
            WrappedCommand::class,
        ]);
    }
}
