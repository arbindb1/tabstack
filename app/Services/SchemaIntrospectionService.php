<?php

namespace App\Services;

use App\Models\DatabaseConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Schema;
use PDOException;

class SchemaIntrospectionService
{
    public function __construct(private readonly DynamicConnectionService $connections) {}

    /**
     * Build a tree of tables and columns for a saved connection.
     *
     * @return list<array{name: string, columns: list<array{name: string, type: string, nullable: bool}>}>
     */
    public function tree(DatabaseConnection $connection): array
    {
        $laravelConnection = $this->connections->connect($connection);

        $name = $this->connections->nameFor($connection);

        try {
            $tables = Schema::connection($name)->getTables($this->currentSchema($laravelConnection));

            return array_values(collect($tables)
                ->map(fn (array $table) => $this->describeTable($name, $table['name']))
                ->all());
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Columns for a single table on a saved connection.
     *
     * @return list<array{name: string, type: string, nullable: bool}>
     */
    public function columns(DatabaseConnection $connection, string $table): array
    {
        $this->connections->connect($connection);

        try {
            return $this->describeTable($this->connections->nameFor($connection), $table)['columns'];
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Whether the table exists in the connection's current schema.
     */
    public function tableExists(Connection $connection, string $table): bool
    {
        $tables = $connection->getSchemaBuilder()->getTables($this->currentSchema($connection));

        return in_array($table, array_column($tables, 'name'), true);
    }

    /**
     * The schema that unqualified table names resolve to: the search path's
     * current schema (PostgreSQL), the database (MySQL) or "main" (SQLite).
     *
     * @return string|array<string>|null
     */
    private function currentSchema(Connection $connection): string|array|null
    {
        return $connection->getDriverName() === 'pgsql'
            ? (string) ($connection->scalar('select current_schema()') ?? 'public')
            : $connection->getSchemaBuilder()->getCurrentSchemaListing();
    }

    /**
     * Primary key columns in key order; empty when the table has none.
     *
     * @return list<string>
     */
    public function primaryKeyColumns(Connection $connection, string $table): array
    {
        $primary = collect($connection->getSchemaBuilder()->getIndexes($table))->firstWhere('primary', true);

        return $primary['columns'] ?? [];
    }

    /**
     * @return array{name: string, columns: list<array{name: string, type: string, nullable: bool}>}
     */
    protected function describeTable(string $connectionName, string $table): array
    {
        return [
            'name' => $table,
            'columns' => array_values(collect(Schema::connection($connectionName)->getColumns($table))
                ->map(fn (array $column) => [
                    'name' => $column['name'],
                    'type' => $column['type_name'],
                    'nullable' => $column['nullable'],
                ])
                ->all()),
        ];
    }
}
