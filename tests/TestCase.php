<?php

namespace Jtargosz\Wrapped\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Support\Clock;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\TemporaryDirectory;
use Jtargosz\Wrapped\WrappedServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Symfony\Component\Console\Output\BufferedOutput;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app)
    {
        return [WrappedServiceProvider::class];
    }

    protected string $snapshotDirectory = '';

    /**
     * A fresh Laravel app always has a key; Testbench does not, and the
     * web middleware encrypts cookies.
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('w', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Snapshots go to a temporary folder, not into Testbench's skeleton in vendor/.
        $this->snapshotDirectory = $this->temporaryDirectory().DIRECTORY_SEPARATOR.'wrapped';
        $this->app->instance(SnapshotStore::class, new SnapshotStore($this->snapshotDirectory));

        // No test talks to Packagist or OSV.dev; recorded answers come from Http::fake().
        Http::preventStrayRequests();
    }

    /**
     * Packagist answers with the recorded advisories of laravel/framework
     * and symfony/http-foundation (tests/Fixtures/packagist), and knows
     * every other package as one without advisories.
     *
     * @param  list<string>  $unknown  packages Packagist has no data on
     */
    protected function fakePackagist(array $unknown = []): void
    {
        $recorded = json_decode((string) file_get_contents(__DIR__.'/Fixtures/packagist/advisories.json'), true);

        Http::fake(['packagist.org/api/security-advisories/*' => static function (Request $request) use ($recorded, $unknown) {
            $advisories = [];

            foreach ((array) ($request->data()['packages'] ?? []) as $package) {
                if (! in_array($package, $unknown, true)) {
                    $advisories[$package] = $recorded['advisories'][$package] ?? [];
                }
            }

            return Http::response(['advisories' => $advisories]);
        }]);
    }

    /**
     * OSV.dev answers with the recorded results of 15.12.2026
     * (tests/Fixtures/osv) for lodash 4.17.20, @ctrl/tinycolor 4.1.1 and
     * vite 7.1.11, and with no vulnerabilities for anything else.
     *
     * @param  array<string, array<string, mixed>>  $extra  name@version => a result, e.g. with next_page_token
     * @param  array<string, array<string, mixed>>  $vulns  id => an entry not in the fixtures
     */
    protected function fakeOsv(array $extra = [], array $vulns = []): void
    {
        $directory = __DIR__.'/Fixtures/osv';
        $recorded = json_decode((string) file_get_contents($directory.'/querybatch.json'), true);
        $results = [
            'lodash@4.17.20' => $recorded['results'][0],
            '@ctrl/tinycolor@4.1.1' => $recorded['results'][1],
            'vite@7.1.11' => $recorded['results'][2],
        ];

        Http::fake([
            'api.osv.dev/v1/querybatch' => static function (Request $request) use ($results, $extra) {
                $answers = [];

                foreach ((array) ($request->data()['queries'] ?? []) as $query) {
                    $key = $query['package']['name'].'@'.$query['version'];

                    if (isset($query['page_token'])) {
                        $answers[] = $extra[$key.'#'.$query['page_token']] ?? (object) [];

                        continue;
                    }

                    $answers[] = $extra[$key] ?? $results[$key] ?? (object) [];
                }

                return Http::response(['results' => $answers]);
            },
            'api.osv.dev/v1/vulns/*' => static function (Request $request) use ($directory, $vulns) {
                $id = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH) ?: ''));

                if (isset($vulns[$id])) {
                    return Http::response($vulns[$id]);
                }

                $file = $directory.'/'.$id.'.json';

                return is_file($file) ? Http::response((string) file_get_contents($file), 200, ['Content-Type' => 'application/json']) : Http::response(['code' => 5, 'message' => 'Bug not found.'], 404);
            },
        ]);
    }

    protected function freezeClock(string $moment): void
    {
        $this->app->instance(Clock::class, FixedClock::at($moment));
    }

    /**
     * An empty folder that is deleted after the test.
     */
    protected function temporaryDirectory(): string
    {
        $directory = TemporaryDirectory::create();

        $this->beforeApplicationDestroyed(static fn () => TemporaryDirectory::delete($directory));

        return $directory;
    }

    protected function repository(string $branch = 'main'): GitRepoBuilder
    {
        return GitRepoBuilder::create($this->temporaryDirectory(), $branch);
    }

    /**
     * A Git that does not look for a repository above $ceiling, so a test
     * folder is never mistaken for part of a repository around it.
     *
     * @param  array<string, string|false>  $env
     */
    protected function isolatedGit(string $ceiling, array $env = []): Git
    {
        return new Git('git', ['GIT_CEILING_DIRECTORIES' => $ceiling] + $env);
    }

    /**
     * Runs `php artisan wrapped` and returns the exit code and all output,
     * stderr included.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    protected function wrapped(array $options = []): array
    {
        $buffer = new BufferedOutput;
        $code = Artisan::call('wrapped', $options, $buffer);

        return [$code, $buffer->fetch()];
    }

    /**
     * A connection to the MySQL or PostgreSQL test database, configured from
     * WRAPPED_TEST_{MYSQL|PGSQL}_* variables. Without them the test is skipped.
     */
    protected function databaseConnection(string $driver): string
    {
        $prefix = 'WRAPPED_TEST_'.strtoupper($driver).'_';
        $host = getenv($prefix.'HOST');

        if (! is_string($host) || $host === '') {
            $this->markTestSkipped(sprintf(
                'Set %sHOST, DATABASE, USERNAME and PASSWORD to run the %s tests (docker/check.sh db does it).',
                $prefix,
                $driver
            ));
        }

        $name = 'wrapped_'.$driver;
        $config = [
            'driver' => $driver,
            'host' => $host,
            'port' => getenv($prefix.'PORT') ?: ($driver === 'mysql' ? '3306' : '5432'),
            'database' => getenv($prefix.'DATABASE') ?: 'wrapped',
            'username' => getenv($prefix.'USERNAME') ?: 'wrapped',
            'password' => getenv($prefix.'PASSWORD') ?: '',
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
            'prefix' => '',
        ];

        if ($driver === 'pgsql') {
            $config['search_path'] = 'public';
            $config['sslmode'] = 'prefer';
        }

        $this->app['config']->set('database.connections.'.$name, $config);

        return $name;
    }
}
