<?php

namespace App\Services;

use App\Models\DatabaseConnection;
use App\Support\SqlIdentifier;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
     * Everything the explorer lists: tables, views and routines of the current
     * schema, and the schemas the workspace can switch to.
     *
     * @return array{schema: ?string, schemas: list<string>, tables: list<array{name: string, columns: list<array{name: string, type: string, nullable: bool}>}>, views: list<array{name: string, columns: list<array{name: string, type: string, nullable: bool}>}>, routines: list<array{name: string, type: string, signature: string}>}
     */
    public function overview(DatabaseConnection $connection): array
    {
        $tables = $this->tree($connection);
        $database = $this->connections->connect($connection);
        $name = $this->connections->nameFor($connection);

        try {
            $current = $this->currentSchema($database);

            $views = array_values(collect($database->getSchemaBuilder()->getViews($current))
                ->map(fn (array $view) => $this->describeTable($name, $view['name']))
                ->all());

            return [
                'schema' => is_array($current) ? ($current[0] ?? null) : $current,
                'schemas' => $this->schemas($database),
                'tables' => $tables,
                'views' => $views,
                'routines' => $this->routines($database),
            ];
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Databases (MySQL) or schemas (PostgreSQL) the workspace can switch to.
     * This is the allowlist for a user-supplied schema name.
     *
     * @return list<string>
     */
    public function schemas(Connection $connection): array
    {
        if ($connection->getDriverName() === 'sqlite') {
            return [];
        }

        return array_column($connection->getSchemaBuilder()->getSchemas(), 'name');
    }

    /**
     * Stored functions and procedures of the current schema.
     *
     * @return list<array{name: string, type: string, signature: string}>
     */
    public function routines(Connection $connection): array
    {
        $rows = match ($connection->getDriverName()) {
            'mysql' => $connection->select(
                "select r.routine_name as name, r.routine_type as type,
                        (select group_concat(concat(p.parameter_name, ' ', p.dtd_identifier) order by p.ordinal_position separator ', ')
                         from information_schema.parameters p
                         where p.specific_schema = r.routine_schema and p.specific_name = r.specific_name and p.ordinal_position > 0) as signature
                 from information_schema.routines r where r.routine_schema = schema() order by r.routine_name",
            ),
            'pgsql' => $connection->select(
                "select p.proname as name,
                        case p.prokind when 'p' then 'PROCEDURE' else 'FUNCTION' end as type,
                        pg_get_function_identity_arguments(p.oid) as signature
                 from pg_proc p join pg_namespace n on n.oid = p.pronamespace
                 where n.nspname = current_schema() and p.prokind in ('f', 'p')
                 order by p.proname, 3",
            ),
            default => [],
        };

        return array_map(fn (object $row) => [
            'name' => (string) $row->name,
            'type' => strtolower((string) $row->type),
            'signature' => (string) ($row->signature ?? ''),
        ], $rows);
    }

    /**
     * The statement that creates a view or routine, for reading in an editor.
     *
     * @param  'view'|'function'|'procedure'  $kind
     *
     * @throws NotFoundHttpException
     */
    public function definition(DatabaseConnection $connection, string $kind, string $name): string
    {
        $database = $this->connections->connect($connection);

        try {
            if ($kind === 'view') {
                $view = collect($database->getSchemaBuilder()->getViews($this->currentSchema($database)))
                    ->firstWhere('name', $name);

                if ($view === null) {
                    throw new NotFoundHttpException('View not found.');
                }

                $definition = trim((string) $view['definition']);

                // SQLite keeps the whole statement; the others only the query.
                return preg_match('/^create\s/i', $definition) === 1
                    ? $definition
                    : 'CREATE VIEW '.SqlIdentifier::quote($database->getDriverName(), $name)." AS\n".$definition;
            }

            if (! in_array($name, array_column($this->routines($database), 'name'), true)) {
                throw new NotFoundHttpException('Routine not found.');
            }

            if ($database->getDriverName() === 'pgsql') {
                $rows = $database->select(
                    "select pg_get_functiondef(p.oid) as definition
                     from pg_proc p join pg_namespace n on n.oid = p.pronamespace
                     where n.nspname = current_schema() and p.proname = ? and p.prokind = ?
                     order by 1",
                    [$name, $kind === 'procedure' ? 'p' : 'f'],
                );

                return implode(";\n\n", array_map(fn (object $row) => trim((string) $row->definition), $rows));
            }

            // The name is one the server itself listed above.
            $row = (array) $database->selectOne(
                'show create '.($kind === 'procedure' ? 'procedure ' : 'function ').SqlIdentifier::quote('mysql', $name),
            );

            return (string) ($row['Create Procedure'] ?? $row['Create Function'] ?? '');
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
     * Columns, indexes and foreign keys of one table or view.
     *
     * @return array{kind: 'table'|'view', columns: list<array{name: string, type: string, nullable: bool, default: ?string, auto_increment: bool, generated: ?string, comment: ?string, primary: bool}>, indexes: list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>, foreign_keys: list<array{name: ?string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}>}
     *
     * @throws NotFoundHttpException
     */
    public function structure(DatabaseConnection $connection, string $table): array
    {
        $database = $this->connections->connect($connection);

        try {
            $isTable = $this->tableExists($database, $table);

            if (! $isTable && ! $this->viewExists($database, $table)) {
                throw new NotFoundHttpException('Table not found.');
            }

            $builder = $database->getSchemaBuilder();
            $indexes = $isTable ? $builder->getIndexes($table) : [];
            $primary = collect($indexes)->firstWhere('primary', true)['columns'] ?? [];

            return [
                'kind' => $isTable ? 'table' : 'view',
                'columns' => array_map(fn (array $column) => [
                    'name' => $column['name'],
                    'type' => $column['type'],
                    'nullable' => $column['nullable'],
                    'default' => is_scalar($column['default']) ? (string) $column['default'] : null,
                    'auto_increment' => $column['auto_increment'],
                    'generated' => $column['generation']['expression'] ?? null,
                    'comment' => $column['comment'] === '' ? null : $column['comment'],
                    'primary' => in_array($column['name'], $primary, true),
                ], $builder->getColumns($table)),
                'indexes' => $indexes,
                'foreign_keys' => $isTable ? $this->foreignKeys($database, $table) : [],
            ];
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Primary and foreign keys of every table, for the diagram.
     *
     * @return list<array{name: string, primary_key: list<string>, foreign_keys: list<array{name: ?string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}>}>
     */
    public function relations(DatabaseConnection $connection): array
    {
        $database = $this->connections->connect($connection);

        try {
            $tables = array_column($database->getSchemaBuilder()->getTables($this->currentSchema($database)), 'name');

            return array_map(fn (string $table) => [
                'name' => $table,
                'primary_key' => $this->primaryKeyColumns($database, $table),
                'foreign_keys' => $this->foreignKeys($database, $table),
            ], $tables);
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Foreign keys of a table that point inside the current schema.
     *
     * @return list<array{name: ?string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}>
     */
    public function foreignKeys(Connection $connection, string $table): array
    {
        $current = $this->currentSchema($connection);
        $current = is_array($current) ? $current : [$current];

        return array_values(collect($connection->getSchemaBuilder()->getForeignKeys($table))
            ->filter(fn (array $key) => $key['foreign_schema'] === null || in_array($key['foreign_schema'], $current, true))
            ->map(fn (array $key) => [
                'name' => $key['name'],
                'columns' => $key['columns'],
                'foreign_table' => $key['foreign_table'],
                'foreign_columns' => $key['foreign_columns'],
                'on_update' => $key['on_update'],
                'on_delete' => $key['on_delete'],
            ])
            ->all());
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
     * Whether a view of this name exists in the connection's current schema.
     */
    public function viewExists(Connection $connection, string $view): bool
    {
        $views = $connection->getSchemaBuilder()->getViews($this->currentSchema($connection));

        return in_array($view, array_column($views, 'name'), true);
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
