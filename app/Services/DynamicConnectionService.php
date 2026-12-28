<?php

namespace App\Services;

use App\Exceptions\DatabaseConnectionException;
use App\Models\DatabaseConnection;
use App\Support\SqlitePathGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDOException;
use Throwable;

class DynamicConnectionService
{
    public function __construct(private readonly SqlitePathGuard $sqlitePaths) {}

    /**
     * Open a runtime connection to a saved DatabaseConnection.
     */
    public function connect(DatabaseConnection $connection): Connection
    {
        $name = $this->nameFor($connection);
        $attributes = $connection->toConnectionConfig();

        config(["database.connections.{$name}" => $this->toLaravelConfig($attributes)]);

        try {
            $resolved = DB::connection($name);
            $resolved->getPdo();
        } catch (PDOException $e) {
            DB::purge($name);

            throw new DatabaseConnectionException($this->failureMessage($e, $attributes, $connection->id));
        }

        return $resolved;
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
     * @param  array{driver: string, host: ?string, port: ?string, database: string, username: ?string, password: ?string}  $attributes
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
     * Log a connection failure with credentials redacted and return a
     * client-safe description of it.
     *
     * @param  array{driver: string, host: ?string, port: ?string, database: string, username: ?string, password: ?string}  $attributes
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
     * Replace a connection's credentials and location in a message.
     *
     * @param  array{driver: string, host: ?string, port: ?string, database: string, username: ?string, password: ?string}  $attributes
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
     * @param  array{driver: string, host: ?string, port: ?string, database: string, username: ?string, password: ?string}  $attributes
     * @return array<string, mixed>
     */
    protected function toLaravelConfig(array $attributes): array
    {
        return match ($attributes['driver']) {
            'sqlite' => [
                'driver' => 'sqlite',
                'database' => $this->sqlitePaths->resolve($attributes['database']),
            ],
            'mysql' => [
                'driver' => 'mysql',
                'host' => $attributes['host'],
                'port' => $attributes['port'],
                'database' => $attributes['database'],
                'username' => $attributes['username'],
                'password' => $attributes['password'],
                'charset' => 'utf8mb4',
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => $attributes['host'],
                'port' => $attributes['port'],
                'database' => $attributes['database'],
                'username' => $attributes['username'],
                'password' => $attributes['password'],
                'charset' => 'utf8',
            ],
            default => throw new InvalidArgumentException("Unsupported driver [{$attributes['driver']}]."),
        };
    }
}
