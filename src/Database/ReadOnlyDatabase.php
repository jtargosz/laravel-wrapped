<?php

namespace Jtargosz\Wrapped\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The app's database, for counting only. Wrapped opens its own copy of
 * the connection with short timeouts and a read-only session, runs
 * aggregate queries through the Query Builder (COUNT with WHERE and LIKE
 * on a prefix), and never reads a value into PHP.
 *
 * Errors become the exception's class name: driver messages carry the
 * host, port and user.
 */
final class ReadOnlyDatabase
{
    public const CONNECT_SECONDS = 5;

    public const STATEMENT_SECONDS = 10;

    private const NAME = 'wrapped_read_only';

    private ?Connection $connection = null;

    private ?string $driver = null;

    private ?string $error = null;

    /** @var array<string, mixed> */
    private array $config = [];

    public function __construct(private DatabaseManager $db) {}

    /**
     * Opens the connection; false with error() set when it cannot.
     */
    public function open(?string $name = null): bool
    {
        $this->close();
        $name ??= (string) config('database.default');
        $config = config('database.connections.'.$name);

        if (! is_array($config) || ! is_string($config['driver'] ?? null)) {
            $this->error = 'UnknownConnection';

            return false;
        }

        $this->config = $config;
        $this->driver = $config['driver'];
        config(['database.connections.'.self::NAME => $this->withTimeouts($config)]);

        try {
            $connection = $this->db->connection(self::NAME);
            // Laravel reconnects after errors it takes for a lost connection,
            // and PostgreSQL's "read-only transaction" error is one of them
            // (for database failover). A new connection would not be read-only.
            $connection->setReconnector(static function (): void {
                throw new RuntimeException('Wrapped does not reconnect to the database.');
            });
            $this->session($connection);
            $this->connection = $connection;

            return true;
        } catch (Throwable $e) {
            $this->error = class_basename($e);
            $this->close();

            return false;
        }
    }

    public function close(): void
    {
        try {
            $this->db->purge(self::NAME);
        } catch (Throwable) {
            // Nothing was open.
        }

        $this->connection = null;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function driver(): ?string
    {
        return $this->driver;
    }

    /**
     * The settings of the opened connection, for the transport check.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    /**
     * @return list<string>|null null when the table is not there or cannot be read
     */
    public function columns(string $table): ?array
    {
        return $this->guard(function (Connection $connection) use ($table): ?array {
            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                return null;
            }

            return array_map('strval', $connection->getSchemaBuilder()->getColumnListing($table));
        });
    }

    /**
     * Rows where $column is not null, and of those the ones that start with
     * $prefix. Only the two numbers come back.
     *
     * @return array{rows: int, matching: int}|null
     */
    public function count(string $table, string $column, string $prefix): ?array
    {
        return $this->guard(static function (Connection $connection) use ($table, $column, $prefix): array {
            $rows = $connection->table($table)->whereNotNull($column)->count();
            $matching = $rows === 0 ? 0 : $connection->table($table)->where($column, 'like', $prefix.'%')->count();

            return ['rows' => $rows, 'matching' => $matching];
        });
    }

    /**
     * @template T
     *
     * @param  callable(Connection): T  $query
     * @return T|null
     */
    private function guard(callable $query): mixed
    {
        if ($this->connection === null) {
            return null;
        }

        try {
            return $query($this->connection);
        } catch (Throwable $e) {
            $this->error = class_basename($e);

            return null;
        }
    }

    /**
     * Connect timeouts: PDO::ATTR_TIMEOUT for MySQL and PostgreSQL,
     * login_timeout for SQL Server, busy_timeout for SQLite.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withTimeouts(array $config): array
    {
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        $options[PDO::ATTR_TIMEOUT] = self::CONNECT_SECONDS;

        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $options[(int) constant('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')] = self::STATEMENT_SECONDS;
        }

        return array_replace($config, [
            'options' => $options,
            'login_timeout' => self::CONNECT_SECONDS,
            'busy_timeout' => self::CONNECT_SECONDS * 1000,
        ]);
    }

    /**
     * A read-only session with a statement time limit, where the driver
     * has one. These are settings, not queries on data.
     */
    private function session(Connection $connection): void
    {
        $milliseconds = self::STATEMENT_SECONDS * 1000;

        match ($connection->getDriverName()) {
            'sqlite' => $connection->statement('PRAGMA query_only = ON'),
            'pgsql' => $connection->unprepared(sprintf('SET statement_timeout = %d', $milliseconds)) && $connection->unprepared('SET default_transaction_read_only = on'),
            'mysql', 'mariadb' => $this->mysqlSession($connection, $milliseconds),
            'sqlsrv' => $connection->unprepared(sprintf('SET LOCK_TIMEOUT %d', $milliseconds)),
            default => null,
        };
    }

    private function mysqlSession(Connection $connection, int $milliseconds): void
    {
        $version = (string) $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);

        // MySQL limits SELECTs in milliseconds, MariaDB any statement in seconds.
        $connection->unprepared(str_contains(strtolower($version), 'mariadb')
            ? sprintf('SET SESSION max_statement_time = %d', intdiv($milliseconds, 1000))
            : sprintf('SET SESSION max_execution_time = %d', $milliseconds));
        $connection->unprepared('SET SESSION TRANSACTION READ ONLY');
    }
}
