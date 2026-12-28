<?php

namespace App\Services;

use App\Models\DatabaseConnection;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TableDataService
{
    public function __construct(
        private readonly DynamicConnectionService $connections,
        private readonly SchemaIntrospectionService $schema,
    ) {}

    /**
     * Fetch one page of rows from a table on a saved connection.
     *
     * @return array{columns: list<array{name: string, type: string, nullable: bool}>, rows: list<array<string, mixed>>, primary_key_columns: list<string>, total: int, page: int, per_page: int}
     */
    public function paginate(DatabaseConnection $connection, string $table, int $page, int $perPage): array
    {
        try {
            $laravelConnection = $this->connectToTable($connection, $table);

            $total = $laravelConnection->table($table)->count();

            $columns = $this->schema->columns($connection, $table);

            $primaryKey = $this->schema->primaryKeyColumns($laravelConnection, $table);

            $orderBy = $primaryKey
                ?: array_slice(array_column($columns, 'name'), 0, 1);

            $query = $laravelConnection->table($table);

            foreach ($orderBy as $column) {
                $query->orderBy($column);
            }

            $rows = array_values($query
                ->forPage($page, $perPage)
                ->get()
                ->map(fn (object $row) => (array) $row)
                ->all());

            return [
                'columns' => $columns,
                'rows' => $rows,
                'primary_key_columns' => $primaryKey,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
            ];
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Set one column of the row identified by its full primary key.
     *
     * @param  array<array-key, mixed>  $primaryKey  column => value
     * @return array{updated: int, row: array<string, mixed>}
     *
     * @throws InvalidArgumentException when the edit is rejected or the database refuses it
     * @throws NotFoundHttpException when the table or row does not exist
     */
    public function updateCell(DatabaseConnection $connection, string $table, array $primaryKey, string $column, mixed $value): array
    {
        try {
            return $this->performUpdate($connection, $table, $primaryKey, $column, $value);
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * @param  array<array-key, mixed>  $primaryKey
     * @return array{updated: int, row: array<string, mixed>}
     */
    private function performUpdate(DatabaseConnection $connection, string $table, array $primaryKey, string $column, mixed $value): array
    {
        $laravelConnection = $this->connectToTable($connection, $table);

        $keyColumns = $this->schema->primaryKeyColumns($laravelConnection, $table);

        if ($keyColumns === []) {
            throw new InvalidArgumentException('Table has no primary key and cannot be edited inline');
        }

        if (count($primaryKey) !== count($keyColumns)
            || array_diff($keyColumns, array_map(strval(...), array_keys($primaryKey))) !== []) {
            throw new InvalidArgumentException('primary_key must contain exactly these columns: '.implode(', ', $keyColumns).'.');
        }

        // A null would match with IS NULL, which can cover several rows.
        foreach ($primaryKey as $keyValue) {
            if (! is_scalar($keyValue)) {
                throw new InvalidArgumentException('Primary key values must be non-null scalars.');
            }
        }

        if (! in_array($column, array_column($this->schema->columns($connection, $table), 'name'), true)) {
            throw new InvalidArgumentException('Unknown column.');
        }

        $row = function (array $key) use ($laravelConnection, $table, $keyColumns) {
            $query = $laravelConnection->table($table);

            foreach ($keyColumns as $keyColumn) {
                $query->where($keyColumn, '=', $key[$keyColumn]);
            }

            return $query;
        };

        try {
            $updated = $row($primaryKey)->update([$column => $value]);

            // Read back what was stored. MySQL reports 0 for an unchanged
            // value, so only a missing row means the edit found nothing.
            $stored = $row(array_key_exists($column, $primaryKey) ? [...$primaryKey, $column => $value] : $primaryKey)->first();
        } catch (PDOException $e) {
            throw new InvalidArgumentException($this->sanitizedError($e, $connection));
        }

        if ($stored === null) {
            throw new NotFoundHttpException('Row not found. Refresh the table.');
        }

        return ['updated' => $updated, 'row' => (array) $stored];
    }

    private function connectToTable(DatabaseConnection $connection, string $table): Connection
    {
        $laravelConnection = $this->connections->connect($connection);

        if (! $this->schema->tableExists($laravelConnection, $table)) {
            throw new NotFoundHttpException('Table not found.');
        }

        return $laravelConnection;
    }

    /**
     * SQLSTATE and the first line of the driver message, without the statement
     * or its bindings, and with connection details redacted.
     */
    private function sanitizedError(PDOException $e, DatabaseConnection $connection): string
    {
        $state = $e->errorInfo[0] ?? $e->getCode();
        $message = strtok((string) ($e->errorInfo[2] ?? 'Update failed'), "\r\n");

        return "SQLSTATE[{$state}]: ".$this->connections->redact((string) $message, $connection->toConnectionConfig());
    }
}
