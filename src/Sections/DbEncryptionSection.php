<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Crypto\TlsProbe;
use Jtargosz\Wrapped\Database\ReadOnlyDatabase;
use Jtargosz\Wrapped\Sensitive\SensitiveFields;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * How much of the sensitive data is really encrypted in the database,
 * and a "harvest now, decrypt later" matrix: for each category of
 * sensitive data, whether it would stay safe when recorded today and
 * decrypted by a quantum computer later, at rest, on the way to the
 * database, in backups, in integrations and in signatures.
 *
 * Laravel's encrypter writes base64 JSON that starts with {"iv":, so an
 * encrypted value starts with "eyJpdiI6". Only counts are read.
 */
final class DbEncryptionSection implements Section
{
    public const ID = 'db-encryption';

    public const READY = 'ready';

    public const MIGRATE = 'to-migrate';

    public const UNKNOWN = 'unknown';

    public const PREFIX = 'eyJpdiI6';

    private const MAX_COLUMNS = 50;

    private const MAX_TABLES = 30;

    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    public function __construct(
        private ReadOnlyDatabase $database,
        private TlsProbe $probe,
        private SensitiveFields $dictionary,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function run(SectionContext $context): SectionResult
    {
        $sensitive = $context->snapshot->data(SensitiveDataSection::ID);
        $crypto = $context->snapshot->data(CryptoSection::ID);
        $notes = new Notes;
        $fields = array_values(array_filter((array) ($sensitive['fields'] ?? []), 'is_array'));
        $coverage = [];
        $read = false;
        $reason = null;

        if ($sensitive === []) {
            return SectionResult::skipped(self::ID, Note::info('no-sensitive-map', 'The sensitive data map was not built, so there is nothing to count.'));
        }

        if (! $context->database) {
            $reason = 'off';
        } elseif ($context->external) {
            // Another folder is another app; this app's database says nothing about it.
            $reason = 'path';
            $notes->add(Note::info('db-path', 'With --path the database is not read: it belongs to this app, not to the other folder.'));
        } elseif (! $this->database->open($context->connection)) {
            $reason = 'error';
            $notes->add(Note::warning('db-unavailable', sprintf('The database could not be read (%s), so encryption is not counted.', $this->database->error()), 'Check the connection, or use --no-db.'));
        } else {
            $read = true;
            $coverage = $this->coverage($sensitive, $fields);
            $this->database->close();

            if ($this->database->error() !== null) {
                $notes->add(Note::info('db-partial', sprintf('Some columns could not be counted (%s).', $this->database->error())));
            }
        }

        $probe = null;

        if ($context->probeTls !== null) {
            if ($context->offline) {
                $notes->add(Note::info('probe-offline', 'Offline: --probe-tls did not connect.'));
            } else {
                $probe = $this->probe->probe($context->probeTls);

                if ($probe['status'] === TlsProbe::UNAVAILABLE || $probe['status'] === TlsProbe::ERROR) {
                    $notes->add(Note::warning('probe-tls', (string) $probe['reason']));
                }
            }
        }

        $transport = $this->transport($context, $read);
        $backups = $this->backups($sensitive);
        $integrations = $this->integrations($context, $probe);
        $signatures = (string) ($crypto['categories']['signatures']['status'] ?? self::UNKNOWN);
        $signatures = $signatures === CryptoSection::READY ? self::READY : ($signatures === CryptoSection::MIGRATE ? self::MIGRATE : self::UNKNOWN);
        $matrix = [];

        foreach (array_values(array_unique([...array_column($fields, 'category'), ...array_column($coverage, 'category')])) as $category) {
            $matrix[$category] = [
                'rest' => $this->rest($category, $fields, $coverage, $read, $crypto),
                'transport' => $transport['status'],
                'backups' => $backups['status'],
                'integrations' => $integrations['status'],
                'signatures' => $signatures,
            ];
        }

        $encrypted = array_values(array_filter($coverage, static fn (array $column): bool => $column['status'] === SensitiveDataSection::ENCRYPTED));
        $rows = (int) array_sum(array_column($encrypted, 'rows'));
        $encryptedRows = (int) array_sum(array_column($encrypted, 'encrypted'));

        return SectionResult::ok(self::ID, [
            'database' => ['read' => $read, 'reason' => $reason, 'driver' => $read ? $this->database->driver() : null],
            'coverage' => $coverage,
            'summary' => [
                'columns' => count($coverage),
                'encryptedColumns' => count($encrypted),
                'rows' => $rows,
                'encryptedRows' => $encryptedRows,
                'plaintextRows' => $rows - $encryptedRows,
                'share' => $rows > 0 ? round($encryptedRows / $rows, 4) : null,
                'extraColumns' => count(array_filter($coverage, static fn (array $column): bool => $column['source'] === 'database')),
            ],
            'transport' => $transport,
            'backups' => $backups,
            'integrations' => $integrations,
            'probe' => $probe,
            'matrix' => $matrix,
            'categoryNames' => array_combine(array_keys($matrix), array_map(fn (string $category): string => $this->dictionary->categoryName($category), array_keys($matrix))),
            'showCategories' => (bool) ($sensitive['showCategories'] ?? false),
            'retention' => isset($sensitive['signals']['end']['retention']),
        ], $notes);
    }

    /**
     * Row counts for every sensitive column the migrations make, and for
     * sensitive columns that are only in the database.
     *
     * @param  array<string, mixed>  $sensitive
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function coverage(array $sensitive, array $fields): array
    {
        $columns = [];

        foreach ($fields as $field) {
            if ($field['status'] !== SensitiveDataSection::HASHED) {
                $columns[] = ['table' => $field['table'], 'column' => $field['column'], 'category' => $field['category'], 'status' => $field['status'], 'cast' => $field['cast'] ?? null, 'source' => 'migration'];
            }
        }

        $migrations = (array) ($sensitive['migrationColumns'] ?? []);
        $models = (array) ($sensitive['tableModels'] ?? []);

        foreach (array_slice((array) ($sensitive['tableNames'] ?? []), 0, self::MAX_TABLES) as $table) {
            $known = (array) ($migrations[$table] ?? []);

            foreach ($this->database->columns((string) $table) ?? [] as $column) {
                $category = $this->dictionary->category($column, (string) $table);

                if ($category === null || in_array($column, $known, true)) {
                    continue;
                }

                $model = $models[$table] ?? null;
                $status = $model === null ? SensitiveDataSection::NO_MODEL : (string) ($model['casts'][$column] ?? SensitiveDataSection::PLAINTEXT);

                if ($status !== SensitiveDataSection::HASHED) {
                    $columns[] = ['table' => (string) $table, 'column' => $column, 'category' => $category, 'status' => $status, 'cast' => null, 'source' => 'database'];
                }
            }
        }

        $counted = [];

        foreach (array_slice($columns, 0, self::MAX_COLUMNS) as $column) {
            $count = $this->database->count($column['table'], $column['column'], self::PREFIX);

            $counted[] = $column + [
                'rows' => $count['rows'] ?? null,
                'encrypted' => $count['matching'] ?? null,
                'plaintext' => $count === null ? null : $count['rows'] - $count['matching'],
                'share' => $count === null || $count['rows'] === 0 ? null : round($count['matching'] / $count['rows'], 4),
            ];
        }

        return $counted;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  list<array<string, mixed>>  $coverage
     * @param  array<string, mixed>  $crypto
     * @return array{status: string, reason: string}
     */
    private function rest(string $category, array $fields, array $coverage, bool $read, array $crypto): array
    {
        $inCategory = array_values(array_filter($fields, static fn (array $field): bool => $field['category'] === $category));
        $counted = array_values(array_filter($coverage, static fn (array $column): bool => $column['category'] === $category));

        foreach ([...$inCategory, ...$counted] as $field) {
            if (in_array($field['status'], [SensitiveDataSection::PLAINTEXT, SensitiveDataSection::NO_MODEL], true)) {
                return ['status' => self::MIGRATE, 'reason' => 'plaintext-column'];
            }
        }

        foreach ($counted as $column) {
            if ((int) ($column['plaintext'] ?? 0) > 0) {
                return ['status' => self::MIGRATE, 'reason' => 'plaintext-rows'];
            }
        }

        $encrypted = array_filter($inCategory, static fn (array $field): bool => $field['status'] === SensitiveDataSection::ENCRYPTED);

        if ($encrypted === []) {
            return ['status' => self::READY, 'reason' => 'hashed'];
        }

        $symmetric = $crypto['categories']['symmetric'] ?? null;

        if (! is_array($symmetric)) {
            return ['status' => self::UNKNOWN, 'reason' => 'cipher-unknown'];
        }

        if (! ($symmetric['aes256'] ?? false)) {
            return ['status' => self::MIGRATE, 'reason' => 'aes-128'];
        }

        foreach ($counted as $column) {
            if ($column['rows'] === null) {
                return ['status' => self::UNKNOWN, 'reason' => 'not-counted'];
            }
        }

        return $read ? ['status' => self::READY, 'reason' => 'aes-256'] : ['status' => self::UNKNOWN, 'reason' => 'database-not-read'];
    }

    /**
     * The database connection of this environment: no network (SQLite, a
     * socket, localhost), TLS, or plain TCP. The host is never stored.
     *
     * @return array{status: string, where: string, tls: bool|null, driver: string|null}
     */
    private function transport(SectionContext $context, bool $read): array
    {
        if ($context->external) {
            return ['status' => self::UNKNOWN, 'where' => 'unknown', 'tls' => null, 'driver' => null];
        }

        $config = $read ? $this->database->config() : config('database.connections.'.($context->connection ?? (string) config('database.default')));

        if (! is_array($config)) {
            return ['status' => self::UNKNOWN, 'where' => 'unknown', 'tls' => null, 'driver' => null];
        }

        $driver = (string) ($config['driver'] ?? '');
        $host = strtolower(trim((string) (is_array($config['host'] ?? null) ? ($config['host'][0] ?? '') : ($config['host'] ?? ''))));
        $local = $driver === 'sqlite' || ($config['unix_socket'] ?? '') !== '' || in_array($host, self::LOCAL_HOSTS, true);

        if ($local) {
            return ['status' => self::READY, 'where' => 'local', 'tls' => null, 'driver' => $driver];
        }

        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        $sslCa = self::mysqlSslCa();
        $tls = match ($driver) {
            'pgsql' => in_array(strtolower((string) ($config['sslmode'] ?? '')), ['require', 'verify-ca', 'verify-full'], true),
            'mysql', 'mariadb' => ! empty($options[$sslCa]),
            'sqlsrv' => in_array(strtolower((string) ($config['encrypt'] ?? '')), ['yes', 'true', '1', 'strict', 'mandatory'], true) || ($config['encrypt'] ?? null) === true,
            default => false,
        };

        // With TLS, the groups the database server offers decide; Wrapped does not connect to check.
        return ['status' => $tls ? self::UNKNOWN : self::MIGRATE, 'where' => 'remote', 'tls' => $tls, 'driver' => $driver];
    }

    /**
     * The PDO option for MySQL's CA file: Pdo\Mysql::ATTR_SSL_CA from PHP 8.4,
     * PDO::MYSQL_ATTR_SSL_CA before (deprecated in 8.5).
     */
    public static function mysqlSslCa(): int
    {
        if (defined('Pdo\Mysql::ATTR_SSL_CA')) {
            return (int) constant('Pdo\Mysql::ATTR_SSL_CA');
        }

        return defined('PDO::MYSQL_ATTR_SSL_CA') ? (int) constant('PDO::MYSQL_ATTR_SSL_CA') : 1012;
    }

    /**
     * @param  array<string, mixed>  $sensitive
     * @return array{status: string, reason: string}
     */
    private function backups(array $sensitive): array
    {
        $signals = (array) ($sensitive['signals']['end'] ?? []);

        if (isset($signals['backup-encryption'])) {
            return ['status' => self::READY, 'reason' => 'encrypted'];
        }

        return isset($signals['backup-tool'])
            ? ['status' => self::MIGRATE, 'reason' => 'not-encrypted']
            : ['status' => self::UNKNOWN, 'reason' => 'outside-the-app'];
    }

    /**
     * Hosts of the URLs in config/services.php, and what --probe-tls said.
     *
     * @param  array<string, mixed>|null  $probe
     * @return array{status: string, hosts: list<string>, probed: string|null}
     */
    private function integrations(SectionContext $context, ?array $probe): array
    {
        $hosts = [];

        if (! $context->external) {
            $services = config('services');

            if (is_array($services)) {
                array_walk_recursive($services, static function (mixed $value) use (&$hosts): void {
                    if (is_string($value) && preg_match('#^https?://([^/:?\#]+)#i', $value, $match) === 1) {
                        $hosts[strtolower($match[1])] = true;
                    }
                });
            }
        }

        $hosts = array_keys($hosts);
        sort($hosts);
        $probed = is_array($probe) && in_array($probe['status'], [TlsProbe::HYBRID, TlsProbe::CLASSICAL], true) ? (string) $probe['host'] : null;

        if ($context->external) {
            $status = self::UNKNOWN;
        } elseif ($hosts === []) {
            $status = self::READY;
        } elseif ($probed !== null && $hosts === [$probed]) {
            $status = $probe['status'] === TlsProbe::HYBRID ? self::READY : self::MIGRATE;
        } elseif ($probed !== null && in_array($probed, $hosts, true) && $probe['status'] === TlsProbe::CLASSICAL) {
            $status = self::MIGRATE;
        } else {
            $status = self::UNKNOWN;
        }

        return ['status' => $status, 'hosts' => $hosts, 'probed' => $probed];
    }
}
