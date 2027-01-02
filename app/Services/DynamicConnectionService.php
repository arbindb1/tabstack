<?php

namespace App\Services;

use App\Exceptions\DatabaseConnectionException;
use App\Exceptions\MissingSchemaException;
use App\Models\DatabaseConnection;
use App\Support\SqlitePathGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * @phpstan-import-type ConnectionAttributes from DatabaseConnection
 */
class DynamicConnectionService
{
    /** Seconds to wait for a server to accept the connection. */
    private const CONNECT_TIMEOUT = 10;

    public function __construct(private readonly SqlitePathGuard $sqlitePaths) {}

    /**
     * Open a runtime connection to a saved DatabaseConnection.
     */
    public function connect(DatabaseConnection $connection): Connection
    {
        $name = $this->nameFor($connection);

        try {
            return $this->open($name, $connection->toConnectionConfig());
        } catch (MissingSchemaException) {
            // The chosen database or schema was dropped: go back to the default.
            $connection->forceFill(['active_schema' => null])->save();
        } catch (PDOException $e) {
            throw new DatabaseConnectionException($this->failureMessage($e, $connection->toConnectionConfig(), $connection->id));
        }

        try {
            return $this->open($name, $connection->toConnectionConfig());
        } catch (PDOException $e) {
            throw new DatabaseConnectionException($this->failureMessage($e, $connection->toConnectionConfig(), $connection->id));
        }
    }

    /**
     * The Laravel connection name used for a saved DatabaseConnection.
     */
    public function nameFor(DatabaseConnection $connection): string
    {
        return $this->connectionName($connection->id);
    }

    /**
     * Attempt to open a connection from raw (unsaved) attributes and report
     * whether it succeeds, without persisting anything.
     *
     * @param  ConnectionAttributes  $attributes
     *
     * @param-out ?string  $error  Sanitized reason when the test fails.
     */
    public function testConnection(array $attributes, ?string &$error = null): bool
    {
        $name = $this->connectionName('test_'.uniqid());

        $error = null;

        try {
            config(["database.connections.{$name}" => $this->toLaravelConfig($attributes)]);

            DB::connection($name)->getPdo();

            return true;
        } catch (DatabaseConnectionException $e) {
            $error = $e->getMessage();

            return false;
        } catch (Throwable $e) {
            $error = $this->failureMessage($e, $attributes);

            return false;
        } finally {
            DB::purge($name);
            config(["database.connections.{$name}" => null]);
        }
    }

    /**
     * The server's id for this session (MySQL connection id, PostgreSQL
     * backend pid), which cancel() needs. Null where a session cannot be
     * interrupted from outside.
     */
    public function sessionId(Connection $connection): ?int
    {
        return match ($connection->getDriverName()) {
            'mysql' => (int) $connection->scalar('select connection_id()'),
            'pgsql' => (int) $connection->scalar('select pg_backend_pid()'),
            default => null,
        };
    }

    /**
     * Interrupt the statement another session of this connection is running.
     * The session itself stays open.
     */
    public function cancel(DatabaseConnection $connection, int $sessionId): bool
    {
        if ($connection->driver === 'sqlite') {
            return false;
        }

        $name = $this->connectionName($connection->id.'_cancel_'.uniqid());

        try {
            config(["database.connections.{$name}" => $this->toLaravelConfig($connection->toConnectionConfig())]);

            $second = DB::connection($name);

            if ($connection->driver === 'pgsql') {
                return (bool) $second->scalar('select pg_cancel_backend(?)', [$sessionId]);
            }

            // KILL takes no bound parameters; the id is an integer of our own.
            $second->statement('kill query '.$sessionId);

            return true;
        } catch (PDOException $e) {
            // The statement has usually just finished by itself.
            return false;
        } finally {
            DB::purge($name);
            config(["database.connections.{$name}" => null]);
        }
    }

    /**
     * Ask the server to stop statements that run longer than this. Not every
     * server can: MySQL limits only SELECT, and SQLite has no such setting.
     */
    public function limitStatementTime(Connection $connection, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        try {
            match (true) {
                $connection instanceof MySqlConnection && $connection->isMaria() => $connection->statement('set session max_statement_time = ?', [$seconds]),
                $connection->getDriverName() === 'mysql' => $connection->statement('set session max_execution_time = ?', [$seconds * 1000]),
                $connection->getDriverName() === 'pgsql' => $connection->select("select set_config('statement_timeout', ?, false)", [(string) ($seconds * 1000)]),
                default => null,
            };
        } catch (PDOException) {
            // An older server without the setting: statements run unlimited.
        }
    }

    /**
     * Log a connection failure with credentials redacted and return a
     * client-safe description of it.
     *
     * @param  ConnectionAttributes  $attributes
     */
    protected function failureMessage(Throwable $e, array $attributes, ?int $connectionId = null): string
    {
        $message = $e->getMessage();

        // Only the message is logged: stack traces can carry the password.
        Log::warning('Database connection failed.', [
            'connection_id' => $connectionId,
            'driver' => $attributes['driver'],
            'code' => $e->getCode(),
            'error' => $this->redact($message, $attributes),
        ]);

        return match (true) {
            (bool) preg_match('/access denied|authentication failed|role .* does not exist|\[1045\]|28P01|no password supplied/i', $message) => 'Authentication failed.',
            (bool) preg_match('/unknown database|database .* does not exist|\[1049\]|3D000/i', $message) => 'Database not found.',
            // Before the next line: MySQL reports TLS failures under code 2002 too.
            (bool) preg_match('/\bSSL\b|\bTLS\b|certificate/i', $message) => 'Could not establish a secure (TLS) connection. Check the SSL mode and the CA certificate.',
            (bool) preg_match('/refused|could not connect|timed out|timeout|\[2002\]|getaddrinfo|could not translate host/i', $message) => 'Connection refused or server unreachable.',
            default => 'Could not connect to the database.',
        };
    }

    /**
     * Log a failure of a query run after connecting, and return a client-safe
     * exception that carries none of the driver message.
     */
    public function queryFailure(PDOException $e, DatabaseConnection $connection): DatabaseConnectionException
    {
        // QueryException appends the SQL and bindings; log the driver's first line only.
        $cause = $e instanceof QueryException ? $e->getPrevious() ?? $e : $e;

        Log::warning('Database query failed.', [
            'connection_id' => $connection->id,
            'driver' => $connection->driver,
            'code' => $e->getCode(),
            'error' => $this->redact((string) strtok($cause->getMessage(), "\r\n"), $connection->toConnectionConfig()),
        ]);

        return new DatabaseConnectionException('Could not read from the database.');
    }

    /**
     * SQLSTATE and the first line of the driver message, with connection
     * details redacted and no statement or bindings.
     */
    public function errorText(PDOException $e, DatabaseConnection $connection, string $fallback = 'The statement failed'): string
    {
        $cause = $e instanceof QueryException ? $e->getPrevious() ?? $e : $e;
        $info = $cause instanceof PDOException ? $cause->errorInfo : null;
        $state = $info[0] ?? $cause->getCode();
        $message = (string) strtok((string) ($info[2] ?? $fallback), "\r\n");

        return "SQLSTATE[{$state}]: ".$this->redact($message, $connection->toConnectionConfig());
    }

    /**
     * Replace a connection's credentials and location in a message.
     *
     * @param  ConnectionAttributes  $attributes
     */
    public function redact(string $message, array $attributes): string
    {
        $secrets = array_filter([
            $attributes['password'],
            $attributes['username'],
            $attributes['host'],
            $attributes['database'],
            $attributes['driver'] === 'sqlite' ? realpath($attributes['database']) : null,
        ]);

        return str_replace($secrets, '[redacted]', $message);
    }

    protected function connectionName(int|string $suffix): string
    {
        return "dynamic_{$suffix}";
    }

    /**
     * Connect under the given name, or return the connection already open
     * under it when its settings have not changed.
     *
     * @param  ConnectionAttributes  $attributes
     *
     * @throws PDOException
     * @throws MissingSchemaException
     */
    private function open(string $name, array $attributes): Connection
    {
        $config = $this->toLaravelConfig($attributes);
        $cached = DB::getConnections()[$name] ?? null;

        // A connection made from older settings must not be reused.
        if ($cached instanceof Connection && $cached->getConfig('tabstack_fingerprint') === $config['tabstack_fingerprint']) {
            return $cached;
        }

        DB::purge($name);
        config(["database.connections.{$name}" => $config]);

        $chosen = ($attributes['schema'] ?? null) !== null;

        try {
            $resolved = DB::connection($name);
            $resolved->getPdo();
            $this->prepareSession($resolved, $attributes);
        } catch (PDOException|MissingSchemaException $e) {
            DB::purge($name);

            throw $chosen && preg_match('/\[1049\]|unknown database/i', $e->getMessage()) === 1
                ? new MissingSchemaException
                : $e;
        }

        // A silent reconnect would lose the session settings made above.
        $resolved->setReconnector(function (): never {
            throw new DatabaseConnectionException('The database connection was lost. Try again.');
        });

        return $resolved;
    }

    /**
     * Session settings that cannot be given when connecting.
     *
     * @param  ConnectionAttributes  $attributes
     */
    private function prepareSession(Connection $connection, array $attributes): void
    {
        $schema = $attributes['schema'] ?? null;
        $readOnly = $attributes['read_only'] ?? false;

        if ($attributes['driver'] === 'pgsql' && $schema !== null) {
            // Bound, so no schema name can break out of the statement.
            $connection->select("select set_config('search_path', ?, false)", ['"'.str_replace('"', '""', $schema).'"']);

            if ($connection->scalar('select current_schema()') === null) {
                throw new MissingSchemaException;
            }
        }

        // The server itself refuses writes, whatever statement is sent.
        if ($readOnly && $attributes['driver'] === 'pgsql') {
            $connection->statement('set default_transaction_read_only = on');
        }

        if ($readOnly && $attributes['driver'] === 'mysql') {
            $connection->statement('set session transaction read only');
        }
    }

    /**
     * @param  ConnectionAttributes  $attributes
     * @return array<string, mixed>
     */
    protected function toLaravelConfig(array $attributes): array
    {
        $mode = $attributes['ssl_mode'] ?? null;
        $ca = $this->certificateFile($attributes['ssl_ca'] ?? null);

        $config = match ($attributes['driver']) {
            'sqlite' => [
                'driver' => 'sqlite',
                'database' => $this->sqlitePaths->resolve($attributes['database']),
                // Opened read-only, the file cannot be changed by any statement.
                'options' => ($attributes['read_only'] ?? false)
                    ? [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]
                    : [],
            ],
            'mysql' => [
                'driver' => 'mysql',
                'host' => $attributes['host'],
                'port' => $attributes['port'],
                'database' => ($attributes['schema'] ?? null) ?? $attributes['database'],
                'username' => $attributes['username'],
                'password' => $attributes['password'],
                'charset' => 'utf8mb4',
                'options' => [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT] + $this->mysqlTlsOptions($mode, $ca),
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => $attributes['host'],
                'port' => $attributes['port'],
                'database' => $attributes['database'],
                'username' => $attributes['username'],
                'password' => $attributes['password'],
                'charset' => 'utf8',
                'options' => [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT],
                ...$this->pgsqlTlsOptions($mode, $ca),
            ],
            default => throw new InvalidArgumentException("Unsupported driver [{$attributes['driver']}]."),
        };

        return [...$config, 'tabstack_fingerprint' => hash('sha256', serialize($attributes))];
    }

    /**
     * @return array<int, mixed>
     */
    private function mysqlTlsOptions(?string $mode, ?string $ca): array
    {
        if ($mode === null) {
            return [];
        }

        return [
            // mysqlnd starts TLS once any of these is set. The cipher list is
            // OpenSSL's own default, so that PHP's CA settings still apply.
            ...($ca === null ? [PDO::MYSQL_ATTR_SSL_CIPHER => 'DEFAULT'] : [PDO::MYSQL_ATTR_SSL_CA => $ca]),
            // It checks the host name whenever it checks the certificate.
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => $mode !== 'require',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pgsqlTlsOptions(?string $mode, ?string $ca): array
    {
        if ($mode === null) {
            return [];
        }

        // With a root certificate libpq verifies even under "require".
        if ($mode === 'require' || $ca === null) {
            return ['sslmode' => $mode];
        }

        return ['sslmode' => $mode, 'sslrootcert' => "'".addcslashes($ca, "\\'")."'"];
    }

    /**
     * The drivers want a file, so the saved certificate is written to one. A
     * CA certificate is public, and the file name is its hash.
     */
    private function certificateFile(?string $pem): ?string
    {
        if ($pem === null || trim($pem) === '') {
            return null;
        }

        $directory = storage_path('framework/cache/tabstack-ssl');
        $path = $directory.DIRECTORY_SEPARATOR.hash('sha256', $pem).'.pem';

        if (! is_file($path)) {
            File::ensureDirectoryExists($directory);
            File::put($path, $pem, true);
        }

        return $path;
    }
}
