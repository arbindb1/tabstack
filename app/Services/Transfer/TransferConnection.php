<?php

namespace App\Services\Transfer;

use App\Models\DatabaseConnection;
use App\Services\DynamicConnectionService;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDOException;

/**
 * Shared connection helpers for the export and import services.
 */
class TransferConnection
{
    public function __construct(private readonly DynamicConnectionService $connections) {}

    public function open(DatabaseConnection $connection): Connection
    {
        return $this->connections->connect($connection);
    }

    /**
     * Tables of the current schema. This is the allowlist for every
     * user-supplied table name.
     *
     * @return list<string>
     */
    public function tables(Connection $database): array
    {
        $schema = $database->getDriverName() === 'pgsql'
            ? (string) ($database->scalar('select current_schema()') ?? 'public')
            : $database->getSchemaBuilder()->getCurrentSchemaListing();

        return array_column($database->getSchemaBuilder()->getTables($schema), 'name');
    }

    /**
     * SQLSTATE and the first line of the driver message, with connection
     * details redacted and no statement or bindings.
     */
    public function errorText(PDOException $e, DatabaseConnection $connection): string
    {
        $state = $e->errorInfo[0] ?? $e->getCode();
        $message = (string) strtok((string) ($e->errorInfo[2] ?? $e->getMessage()), "\r\n");

        return "SQLSTATE[{$state}]: ".$this->connections->redact($message, $connection->toConnectionConfig());
    }

    public function failure(PDOException $e, DatabaseConnection $connection): InvalidArgumentException
    {
        return new InvalidArgumentException($this->errorText($e, $connection));
    }

    /** Quote an identifier for the given driver. */
    public static function quoteName(string $driver, string $name): string
    {
        return $driver === 'mysql'
            ? '`'.str_replace('`', '``', $name).'`'
            : '"'.str_replace('"', '""', $name).'"';
    }
}
