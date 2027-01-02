<?php

namespace App\Services;

use App\Models\DatabaseConnection;
use App\Support\SqlIdentifier;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Structural changes to one table. Every table name is checked against the
 * database's own list before it is quoted into a statement.
 */
class TableOperationsService
{
    public function __construct(
        private readonly DynamicConnectionService $connections,
        private readonly SchemaIntrospectionService $schema,
    ) {}

    /**
     * Delete every row of a table.
     *
     * @throws InvalidArgumentException when the database refuses
     * @throws NotFoundHttpException
     */
    public function truncate(DatabaseConnection $connection, string $table): void
    {
        $this->run($connection, function (Connection $database) use ($connection, $table): void {
            $this->requireTable($database, $table);

            $name = SqlIdentifier::quote($connection->driver, $table);

            if ($connection->driver !== 'sqlite') {
                // Never CASCADE: rows of other tables must not go along silently.
                $database->statement($connection->driver === 'pgsql'
                    ? "truncate table {$name} restart identity"
                    : "truncate table {$name}");

                return;
            }

            // SQLite has no TRUNCATE.
            $database->transaction(function () use ($database, $table, $name): void {
                $database->statement("delete from {$name}");

                if ($database->scalar("select count(*) from sqlite_master where type = 'table' and name = 'sqlite_sequence'")) {
                    $database->table('sqlite_sequence')->where('name', $table)->delete();
                }
            });
        });
    }

    /**
     * Drop a table or a view.
     *
     * @throws InvalidArgumentException when the database refuses
     * @throws NotFoundHttpException
     */
    public function drop(DatabaseConnection $connection, string $table): void
    {
        $this->run($connection, function (Connection $database) use ($connection, $table): void {
            $kind = match (true) {
                $this->schema->tableExists($database, $table) => 'table',
                $this->schema->viewExists($database, $table) => 'view',
                default => throw new NotFoundHttpException('Table not found.'),
            };

            $database->statement("drop {$kind} ".SqlIdentifier::quote($connection->driver, $table));
        });
    }

    /**
     * @throws InvalidArgumentException when the new name is not acceptable or the database refuses
     * @throws NotFoundHttpException
     */
    public function rename(DatabaseConnection $connection, string $table, string $newName): void
    {
        if (! SqlIdentifier::isValidNewName($newName)) {
            throw new InvalidArgumentException('Use letters, digits and underscores for the new name, starting with a letter or underscore.');
        }

        $this->run($connection, function (Connection $database) use ($connection, $table, $newName): void {
            $this->requireTable($database, $table);

            if ($this->schema->tableExists($database, $newName) || $this->schema->viewExists($database, $newName)) {
                throw new InvalidArgumentException('A table or view with this name already exists.');
            }

            $database->statement(sprintf(
                'alter table %s rename to %s',
                SqlIdentifier::quote($connection->driver, $table),
                SqlIdentifier::quote($connection->driver, $newName),
            ));
        });
    }

    /**
     * @param  callable(Connection): void  $operation
     */
    private function run(DatabaseConnection $connection, callable $operation): void
    {
        $database = $this->connections->connect($connection);

        try {
            $operation($database);
        } catch (PDOException $e) {
            throw new InvalidArgumentException($this->connections->errorText($e, $connection));
        }
    }

    private function requireTable(Connection $database, string $table): void
    {
        if (! $this->schema->tableExists($database, $table)) {
            throw new NotFoundHttpException('Table not found.');
        }
    }
}
