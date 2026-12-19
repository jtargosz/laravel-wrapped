<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jtargosz\Wrapped\Crypto\TlsProbe;
use Jtargosz\Wrapped\Database\ReadOnlyDatabase;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Git\RepositoryState;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Report\AgentReport;
use Jtargosz\Wrapped\Report\JsonRenderer;
use Jtargosz\Wrapped\Report\MarkdownRenderer;
use Jtargosz\Wrapped\Sections\DbEncryptionSection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

final class DbEncryptionSectionTest extends TestCase
{
    private const PLAIN = 'PRIVATE-DIAGNOSIS-VALUE';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
        $file = $this->temporaryDirectory().'/app.sqlite';
        touch($file);
        $this->app['config']->set('database.connections.clinic', ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]);
        $this->app['config']->set('database.default', 'clinic');
    }

    public function test_sqlite_with_encrypted_and_plaintext_rows(): void
    {
        $this->patients('clinic', 987, 13, true);

        $result = $this->section();
        $coverage = $this->byColumn($result->data['coverage']);

        $this->assertTrue($result->data['database']['read']);
        $this->assertSame(['rows' => 1000, 'encrypted' => 987, 'plaintext' => 13, 'share' => 0.987], array_intersect_key($coverage['diagnosis'], ['rows' => 1, 'encrypted' => 1, 'plaintext' => 1, 'share' => 1]));
        // A sensitive column the migrations do not make, found in the database.
        $this->assertSame('database', $coverage['nhs_number']['source']);
        $this->assertSame('plaintext', $coverage['nhs_number']['status']);
        $this->assertSame(['status' => 'to-migrate', 'reason' => 'plaintext-column'], $result->data['matrix']['identifier']['rest']);
        $this->assertSame(['status' => 'to-migrate', 'reason' => 'plaintext-rows'], $result->data['matrix']['health']['rest']);
        $this->assertSame('ready', $result->data['transport']['status']);

        $story = $this->story($result);
        $slide = $story->slide('db-encryption');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertSame('98.7%', $slide->headline);
        $this->assertSame('98.7% of the rows in encrypted columns are encrypted; 13 rows plaintext.', $slide->lines[0]);
        $this->assertContains('patients.diagnosis: 98.7% encrypted, 13 rows plaintext', $slide->lines);
        $this->assertContains('patients.nhs_number (only in the database): no encrypted cast, 1,000 rows with a value', $slide->lines);

        $resolutions = implode("\n", $story->slide('resolutions')->lines ?? []);
        $this->assertStringContainsString('Encrypt the 13 plaintext rows of patients.diagnosis. Back up the database first', $resolutions);
        $this->assertStringContainsString("DB::table('patients')->whereNotNull('diagnosis')->where('diagnosis', 'not like', 'eyJpdiI6%')", $resolutions);
        $this->assertStringContainsString('Data you do not keep cannot be decrypted later', $resolutions);

        $this->assertNull($this->story($result, true)->slide('quantum-sensitive'));

        // The model encrypts the column, but 13 rows are plaintext: no public "all encrypted".
        $withMap = (new Snapshot('t', 't', ['project' => 'Clinic']))->withSection(SectionResult::ok('activity', ['commits' => 4]))
            ->withSection(SectionResult::ok('sensitive-data', ['fields' => [['table' => 'patients', 'column' => 'diagnosis', 'category' => 'health', 'status' => 'encrypted', 'logged' => [], 'massAssigned' => [], 'hidden' => true, 'model' => 'App\Models\Patient']], 'summary' => ['fields' => 1, 'protected' => 1, 'logged' => 0]]))
            ->withSection($result);
        $this->assertNull($this->app->make(StoryBuilder::class)->build($withMap, true, new Hide, '2026-12-15')->slide('sensitive-map'));
    }

    public function test_no_value_from_the_database_reaches_the_output(): void
    {
        $this->patients('clinic', 10, 5, true);
        $result = $this->section();
        $story = $this->story($result);
        $snapshot = (new Snapshot('t', 't', []))->withSection($result);
        $agent = (new AgentReport($this->app->make('translator')))->render($story, $snapshot);
        $outputs = [
            (string) json_encode($result->toArray()),
            (new JsonRenderer)->render($story, $snapshot),
            implode("\n", array_merge(...array_map(static fn ($slide): array => $slide->lines, $story->slides))),
            $agent,
            (new MarkdownRenderer)->render($this->story($result, true)),
        ];

        $this->assertStringContainsString('Encrypt the 5 plaintext rows of patients.diagnosis', $agent);

        foreach ($outputs as $output) {
            $this->assertStringNotContainsString(self::PLAIN, $output);
            $this->assertStringNotContainsString('eyJpdiI6eyJ', $output);
        }
    }

    public function test_all_ready_gives_the_public_slide_and_the_badge(): void
    {
        $this->patients('clinic', 50, 0, false);

        $result = $this->section(backups: true);
        $public = $this->story($result, true);
        $slide = $public->slide('quantum-sensitive');

        $this->assertSame(['rest', 'transport', 'backups', 'integrations', 'signatures'], array_keys($result->data['matrix']['health']));
        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertStringContainsString('harvest now, decrypt later', $slide->lines[0]);
        $this->assertStringNotContainsString('Health', implode("\n", $slide->lines));
        $this->assertContains('long-term-safe', array_column($public->badges, 'id'));
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    #[DataProvider('transports')]
    public function test_transport_to_the_database(array $connection, string $status, string $where): void
    {
        $this->app['config']->set('database.connections.remote', $connection);
        $result = $this->section(connection: 'remote', database: false);

        $this->assertSame($status, $result->data['transport']['status']);
        $this->assertSame($where, $result->data['transport']['where']);
        $this->assertStringNotContainsString('db.internal.example', (string) json_encode($result->toArray()));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function transports(): array
    {
        return [
            'socket' => [['driver' => 'mysql', 'host' => 'db.internal.example', 'unix_socket' => '/run/mysqld.sock'], 'ready', 'local'],
            'localhost' => [['driver' => 'pgsql', 'host' => '127.0.0.1'], 'ready', 'local'],
            'plain TCP' => [['driver' => 'pgsql', 'host' => 'db.internal.example', 'sslmode' => 'prefer'], 'to-migrate', 'remote'],
            'TLS' => [['driver' => 'pgsql', 'host' => 'db.internal.example', 'sslmode' => 'verify-full'], 'unknown', 'remote'],
            'MySQL with a CA' => [['driver' => 'mysql', 'host' => 'db.internal.example', 'options' => [DbEncryptionSection::mysqlSslCa() => '/etc/ssl/ca.pem']], 'unknown', 'remote'],
        ];
    }

    public function test_an_unreachable_database_gives_the_exception_class_only(): void
    {
        $this->app['config']->set('database.connections.broken', [
            'driver' => 'mysql', 'host' => '203.0.113.9', 'port' => 1, 'database' => 'x', 'username' => 'PRIVATE-USER', 'password' => 'PRIVATE-PASSWORD',
        ]);

        $result = $this->section(connection: 'broken');
        $json = (string) json_encode($result->toArray());

        $this->assertFalse($result->data['database']['read']);
        $this->assertSame('db-unavailable', $result->notes[0]['code']);
        $this->assertMatchesRegularExpression('/^The database could not be read \([A-Za-z]+\)/', $result->notes[0]['message']);
        $this->assertStringNotContainsString('PRIVATE-', $json);
        $this->assertStringNotContainsString('203.0.113.9', $json);
    }

    public function test_no_db_and_path_skip_the_database(): void
    {
        $this->patients('clinic', 5, 5, true);

        $off = $this->section(database: false);
        $this->assertFalse($off->data['database']['read']);
        $this->assertSame([], $off->data['coverage']);
        $this->assertSame(['status' => 'unknown', 'reason' => 'database-not-read'], $off->data['matrix']['health']['rest']);
        $this->assertSame('The database was not read (--no-db).', $this->story($off)->slide('db-encryption')?->lines[0]);

        $path = $this->section(external: true);
        $this->assertSame('db-path', $path->notes[0]['code']);
        $this->assertSame('unknown', $path->data['transport']['status']);
    }

    public function test_probe_result_decides_integrations(): void
    {
        $this->app['config']->set('services.fhir', ['url' => 'https://fhir.example.com/r4']);
        $this->app->instance(TlsProbe::class, new TlsProbe('/usr/bin/openssl', static fn (array $command): array => [
            'exit' => 0,
            'output' => $command[1] === 'version' ? 'OpenSSL 3.5.10 1 Dec 2026' : (string) file_get_contents(__DIR__.'/../Fixtures/tls/hybrid.txt'),
        ]));
        $this->patients('clinic', 5, 0, false);

        $unprobed = $this->section(database: false);
        $this->assertSame(['status' => 'unknown', 'hosts' => ['fhir.example.com'], 'probed' => null], $unprobed->data['integrations']);

        $probed = $this->section(probe: 'https://fhir.example.com');
        $this->assertSame('ready', $probed->data['integrations']['status']);
        $this->assertSame('fhir.example.com accepts hybrid ML-KEM (X25519MLKEM768).', $this->line($this->story($probed)->slide('quantum-matrix')->lines ?? [], 'fhir'));

        $offline = $this->section(probe: 'https://fhir.example.com', offline: true);
        $this->assertNull($offline->data['probe']);
        $this->assertSame('probe-offline', $offline->notes[0]['code']);
    }

    #[Group('db')]
    #[DataProvider('servers')]
    public function test_mysql_and_postgresql(string $driver): void
    {
        $connection = $this->databaseConnection($driver);
        $this->app['config']->set('database.default', $connection);
        $this->patients($connection, 20, 3, true);

        $result = $this->section();
        $coverage = $this->byColumn($result->data['coverage']);

        $this->assertTrue($result->data['database']['read'], (string) json_encode($result->notes));
        $this->assertSame(['rows' => 23, 'encrypted' => 20, 'plaintext' => 3], array_intersect_key($coverage['diagnosis'], ['rows' => 1, 'encrypted' => 1, 'plaintext' => 1]));
        $this->assertReadOnly($connection);
    }

    public function test_the_session_is_read_only(): void
    {
        $this->patients('clinic', 1, 1, false);

        $this->assertReadOnly('clinic');
    }

    private function assertReadOnly(string $connection): void
    {
        $database = $this->app->make(ReadOnlyDatabase::class);
        $this->assertTrue($database->open($connection));
        $before = DB::connection($connection)->table('patients')->count();

        try {
            DB::connection('wrapped_read_only')->table('patients')->insert(['name' => 'x']);
            $this->fail('The read-only session wrote a row.');
        } catch (Throwable) {
            $this->assertSame($before, DB::connection($connection)->table('patients')->count());
        } finally {
            $database->close();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function servers(): array
    {
        return ['MySQL' => ['mysql'], 'PostgreSQL' => ['pgsql']];
    }

    private function patients(string $connection, int $encrypted, int $plain, bool $extra): void
    {
        $schema = Schema::connection($connection);
        $schema->dropIfExists('patients');
        $schema->create('patients', static function (Blueprint $table) use ($extra): void {
            $table->id();
            $table->text('diagnosis')->nullable();
            $table->string('name');

            if ($extra) {
                $table->string('nhs_number')->nullable();
            }
        });

        $rows = [];

        for ($i = 0; $i < $encrypted + $plain; $i++) {
            $rows[] = ['diagnosis' => $i < $encrypted ? Crypt::encryptString(self::PLAIN) : self::PLAIN, 'name' => 'Patient '.$i] + ($extra ? ['nhs_number' => '943 476 5919'] : []);
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::connection($connection)->table('patients')->insert($chunk);
        }

        DB::connection($connection)->table('patients')->insert(['diagnosis' => null, 'name' => 'Nobody'] + ($extra ? ['nhs_number' => null] : []));
    }

    private function section(?string $connection = null, bool $database = true, bool $external = false, bool $backups = false, ?string $probe = null, bool $offline = false): SectionResult
    {
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $sensitive = SectionResult::ok('sensitive-data', [
            'fields' => [[
                'table' => 'patients', 'column' => 'diagnosis', 'category' => 'health', 'status' => 'encrypted', 'cast' => 'encrypted',
                'model' => 'App\Models\Patient', 'hidden' => true, 'assignable' => false, 'logged' => [], 'massAssigned' => [],
            ]],
            'tableNames' => ['patients'],
            'tableModels' => ['patients' => ['model' => 'App\Models\Patient', 'casts' => ['diagnosis' => 'encrypted']]],
            'migrationColumns' => ['patients' => ['id', 'diagnosis', 'name']],
            'signals' => ['end' => $backups ? ['backup-tool' => 'x', 'backup-encryption' => 'config/backup.php'] : []],
            'showCategories' => false,
        ]);
        $crypto = SectionResult::ok('crypto', ['categories' => [
            'symmetric' => ['status' => 'ready', 'aes256' => true],
            'signatures' => ['status' => 'ready'],
        ]]);
        $snapshot = (new Snapshot('t', 't', []))->withSection($sensitive)->withSection($crypto);
        $repository = new RepositoryInfo(RepositoryState::Ready, sys_get_temp_dir(), sys_get_temp_dir(), '', str_repeat('a', 40), 'main', false);

        return $this->app->make(DbEncryptionSection::class)->run(new SectionContext(
            (new PeriodResolver($clock))->resolve(null), $repository, $clock, $snapshot, $offline, $database,
            external: $external, connection: $connection, probeTls: $probe,
        ));
    }

    private function story(SectionResult $db, bool $public = false): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Clinic', 'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'key' => '2026', 'label' => '2026 so far']]))
            ->withSection(SectionResult::ok('activity', ['commits' => 4]))
            ->withSection($db);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }

    /**
     * @param  list<array<string, mixed>>  $coverage
     * @return array<string, array<string, mixed>>
     */
    private function byColumn(array $coverage): array
    {
        $byColumn = [];

        foreach ($coverage as $column) {
            $byColumn[$column['column']] = $column;
        }

        return $byColumn;
    }

    /**
     * @param  list<string>  $lines
     */
    private function line(array $lines, string $needle): string
    {
        foreach ($lines as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }

        return '';
    }
}
