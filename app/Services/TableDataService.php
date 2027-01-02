<?php

namespace App\Services;

use App\Models\DatabaseConnection;
use App\Support\SqlIdentifier;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @phpstan-type Filter array{column: string, operator: string, value?: mixed}
 * @phpstan-type Sort array{column: string, direction: string}
 * @phpstan-type Changes array{updates?: array<mixed>, inserts?: array<mixed>, deletes?: array<mixed>}
 * @phpstan-type Plan array{updates: list<array{key: array<array-key, scalar>, values: array<array-key, mixed>}>, inserts: list<array<array-key, mixed>>, deletes: list<array<array-key, scalar>>}
 */
class TableDataService
{
    /** Stands for "any column" in a filter. */
    public const ANY_COLUMN = '*';

    public const OPERATORS = [
        '=', '!=', '<', '<=', '>', '>=',
        'contains', 'not_contains', 'starts_with', 'ends_with',
        'in', 'not_in', 'is_null', 'is_not_null',
    ];

    /** Rows changed, added and removed by one commit, at most. */
    public const MAX_CHANGES = 1000;

    public function __construct(
        private readonly DynamicConnectionService $connections,
        private readonly SchemaIntrospectionService $schema,
    ) {}

    /**
     * Fetch one page of rows from a table or view on a saved connection.
     *
     * @param  list<Filter>  $filters
     * @param  'all'|'any'  $match  whether a row must pass every filter or just one
     * @param  Sort|null  $sort
     * @return array{kind: 'table'|'view', columns: list<array{name: string, type: string, nullable: bool, auto_increment: bool, generated: bool, has_default: bool}>, rows: list<array<string, mixed>>, primary_key_columns: list<string>, foreign_keys: list<array{name: ?string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}>, total: int, page: int, per_page: int}
     *
     * @throws InvalidArgumentException when a filter or the sort is rejected
     * @throws NotFoundHttpException when the table does not exist
     */
    public function paginate(DatabaseConnection $connection, string $table, int $page, int $perPage, array $filters = [], string $match = 'all', ?array $sort = null): array
    {
        try {
            $laravelConnection = $this->connections->connect($connection);
            $isTable = $this->schema->tableExists($laravelConnection, $table);

            if (! $isTable && ! $this->schema->viewExists($laravelConnection, $table)) {
                throw new NotFoundHttpException('Table not found.');
            }

            $columns = $this->columnDetails($laravelConnection, $table);
            $names = array_column($columns, 'name');
            $primaryKey = $isTable ? $this->schema->primaryKeyColumns($laravelConnection, $table) : [];

            $query = $laravelConnection->table($table);

            $this->applyFilters($query, $connection->driver, $names, $filters, $match);

            if ($sort !== null && ! in_array($sort['column'], $names, true)) {
                throw new InvalidArgumentException('Unknown column to sort by.');
            }

            try {
                $total = (clone $query)->count();

                if ($sort !== null) {
                    $query->orderBy($sort['column'], $sort['direction'] === 'desc' ? 'desc' : 'asc');
                }

                // The key breaks ties, so that pages do not overlap.
                foreach ($primaryKey ?: array_slice($names, 0, 1) as $column) {
                    if ($column !== ($sort['column'] ?? null)) {
                        $query->orderBy($column);
                    }
                }

                $rows = array_values($query
                    ->forPage($page, $perPage)
                    ->get()
                    ->map(fn (object $row) => (array) $row)
                    ->all());
            } catch (PDOException $e) {
                // A filter value the column's type cannot be compared with.
                if ($filters !== []) {
                    throw new InvalidArgumentException($this->connections->errorText($e, $connection, 'The filter was rejected'));
                }

                throw $e;
            }

            return [
                'kind' => $isTable ? 'table' : 'view',
                'columns' => $columns,
                'rows' => $rows,
                'primary_key_columns' => $primaryKey,
                'foreign_keys' => $isTable ? $this->schema->foreignKeys($laravelConnection, $table) : [],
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
     * Apply edited, added and removed rows in one transaction: all of them,
     * or none. A dry run changes nothing and returns the statements instead.
     *
     * @param  Changes  $changes
     * @return array{updated: int, inserted: int, deleted: int, statements: list<string>}
     *
     * @throws InvalidArgumentException when a change is rejected or the database refuses it
     * @throws NotFoundHttpException when the table or one of the rows does not exist
     */
    public function applyChanges(DatabaseConnection $connection, string $table, array $changes, bool $dryRun = false): array
    {
        try {
            $database = $this->connectToTable($connection, $table);
            $plan = $this->plan($database, $table, $changes);

            if ($dryRun) {
                $logged = $database->pretend(fn () => $this->execute($database, $table, $plan, false));

                return [
                    'updated' => count($plan['updates']),
                    'inserted' => count($plan['inserts']),
                    'deleted' => count($plan['deletes']),
                    'statements' => array_map(
                        fn (array $entry) => $database->getQueryGrammar()->substituteBindingsIntoRawSql(
                            $entry['query'],
                            $database->prepareBindings($entry['bindings']),
                        ),
                        $logged,
                    ),
                ];
            }

            try {
                $database->transaction(fn () => $this->execute($database, $table, $plan, true));
            } catch (PDOException $e) {
                throw new InvalidArgumentException($this->connections->errorText($e, $connection, 'The changes were rejected').' Nothing was changed.');
            }

            return [
                'updated' => count($plan['updates']),
                'inserted' => count($plan['inserts']),
                'deleted' => count($plan['deletes']),
                'statements' => [],
            ];
        } catch (PDOException $e) {
            throw $this->connections->queryFailure($e, $connection);
        }
    }

    /**
     * Column details for the grid and for building new rows.
     *
     * @return list<array{name: string, type: string, nullable: bool, auto_increment: bool, generated: bool, has_default: bool}>
     */
    private function columnDetails(Connection $connection, string $table): array
    {
        return array_map(fn (array $column) => [
            'name' => $column['name'],
            'type' => $column['type_name'],
            'nullable' => $column['nullable'],
            'auto_increment' => $column['auto_increment'],
            'generated' => $column['generation'] !== null,
            'has_default' => $column['default'] !== null,
        ], $connection->getSchemaBuilder()->getColumns($table));
    }

    /**
     * @param  list<string>  $columns  the table's own column names: the allowlist
     * @param  list<Filter>  $filters
     */
    private function applyFilters(Builder $query, string $driver, array $columns, array $filters, string $match): void
    {
        if ($filters === []) {
            return;
        }

        $boolean = $match === 'any' ? 'or' : 'and';

        $query->where(function (Builder $group) use ($driver, $columns, $filters, $boolean): void {
            foreach ($filters as $filter) {
                $this->applyFilter($group, $driver, $columns, $filter, $boolean);
            }
        });
    }

    /**
     * @param  list<string>  $columns
     * @param  Filter  $filter
     */
    private function applyFilter(Builder $query, string $driver, array $columns, array $filter, string $boolean): void
    {
        $column = $filter['column'];
        $operator = $filter['operator'];
        $value = $filter['value'] ?? null;

        if (! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException('Unknown filter operator.');
        }

        if ($column === self::ANY_COLUMN) {
            if ($operator !== 'contains' || ! is_scalar($value)) {
                throw new InvalidArgumentException('Searching every column only works with "contains".');
            }

            $query->where(function (Builder $any) use ($driver, $columns, $value): void {
                foreach ($columns as $name) {
                    $any->orWhereRaw($this->likeExpression($driver, $name), [$this->likePattern('contains', (string) $value)]);
                }
            }, null, null, $boolean);

            return;
        }

        if (! in_array($column, $columns, true)) {
            throw new InvalidArgumentException('Unknown column in a filter.');
        }

        if ($operator === 'is_null' || $operator === 'is_not_null') {
            $query->whereNull($column, $boolean, $operator === 'is_not_null');

            return;
        }

        if ($operator === 'in' || $operator === 'not_in') {
            $values = is_array($value) ? array_values($value) : array_map(trim(...), explode(',', (string) (is_scalar($value) ? $value : '')));

            if ($values === [] || array_filter($values, fn (mixed $item) => ! is_scalar($item)) !== []) {
                throw new InvalidArgumentException('A list filter needs one or more values.');
            }

            $query->whereIn($column, $values, $boolean, $operator === 'not_in');

            return;
        }

        if (! is_scalar($value)) {
            throw new InvalidArgumentException('A filter needs a value.');
        }

        if (in_array($operator, ['contains', 'not_contains', 'starts_with', 'ends_with'], true)) {
            $query->whereRaw(
                $this->likeExpression($driver, $column, $operator === 'not_contains'),
                [$this->likePattern($operator, (string) $value)],
                $boolean,
            );

            return;
        }

        $query->where($column, $operator === '!=' ? '<>' : $operator, $value, $boolean);
    }

    /**
     * A case-insensitive LIKE on a column of any type. The column name comes
     * from the table's own list; the pattern is always bound.
     */
    private function likeExpression(string $driver, string $column, bool $negate = false): string
    {
        $name = SqlIdentifier::quote($driver, $column);
        $not = $negate ? 'not ' : '';

        return match ($driver) {
            'pgsql' => "cast({$name} as text) {$not}ilike ? escape '!'",
            'mysql' => "cast({$name} as char) {$not}like ? escape '!'",
            default => "{$name} {$not}like ? escape '!'",
        };
    }

    private function likePattern(string $operator, string $value): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);

        return match ($operator) {
            'starts_with' => $escaped.'%',
            'ends_with' => '%'.$escaped,
            default => '%'.$escaped.'%',
        };
    }

    /**
     * Check every change against the table before anything is written.
     *
     * @param  Changes  $changes
     * @return Plan
     */
    private function plan(Connection $database, string $table, array $changes): array
    {
        $updates = $changes['updates'] ?? [];
        $inserts = $changes['inserts'] ?? [];
        $deletes = $changes['deletes'] ?? [];

        if ($updates === [] && $inserts === [] && $deletes === []) {
            throw new InvalidArgumentException('There are no changes to commit.');
        }

        if (count($updates) + count($inserts) + count($deletes) > self::MAX_CHANGES) {
            throw new InvalidArgumentException('Too many changes at once. Commit at most '.self::MAX_CHANGES.' rows.');
        }

        $keyColumns = $this->schema->primaryKeyColumns($database, $table);
        $columns = $this->columnDetails($database, $table);
        $writable = array_column(array_filter($columns, fn (array $column) => ! $column['generated']), 'name');

        if ($keyColumns === [] && ($updates !== [] || $deletes !== [])) {
            throw new InvalidArgumentException('Table has no primary key, so its rows cannot be edited or deleted.');
        }

        $values = function (mixed $given) use ($writable): array {
            if (! is_array($given)) {
                throw new InvalidArgumentException('The values of a row must be an object.');
            }

            foreach ($given as $column => $value) {
                if (! in_array((string) $column, $writable, true)) {
                    throw new InvalidArgumentException('Unknown or generated column: '.mb_substr((string) $column, 0, 64).'.');
                }

                if (is_array($value)) {
                    throw new InvalidArgumentException('Values must be strings, numbers, booleans or null.');
                }
            }

            return $given;
        };

        $field = fn (mixed $change, string $name): mixed => is_array($change) ? ($change[$name] ?? null) : null;

        return [
            'updates' => array_map(function (mixed $update) use ($keyColumns, $values, $field): array {
                $set = $values($field($update, 'values'));

                if ($set === []) {
                    throw new InvalidArgumentException('An edited row has no changed values.');
                }

                return ['key' => $this->key($keyColumns, $field($update, 'primary_key')), 'values' => $set];
            }, array_values($updates)),
            'inserts' => array_map(fn (mixed $insert) => $values($field($insert, 'values') ?? []), array_values($inserts)),
            'deletes' => array_map(fn (mixed $delete) => $this->key($keyColumns, $field($delete, 'primary_key')), array_values($deletes)),
        ];
    }

    /**
     * The full primary key of one row, or an exception.
     *
     * @param  list<string>  $keyColumns
     * @return array<array-key, scalar>
     */
    private function key(array $keyColumns, mixed $primaryKey): array
    {
        if (! is_array($primaryKey)
            || count($primaryKey) !== count($keyColumns)
            || array_diff($keyColumns, array_map(strval(...), array_keys($primaryKey))) !== []) {
            throw new InvalidArgumentException('primary_key must contain exactly these columns: '.implode(', ', $keyColumns).'.');
        }

        // A null would match with IS NULL, which can cover several rows.
        foreach ($primaryKey as $keyValue) {
            if (! is_scalar($keyValue)) {
                throw new InvalidArgumentException('Primary key values must be non-null scalars.');
            }
        }

        return $primaryKey;
    }

    /**
     * Run a checked plan. Removed rows go first and new rows last, so that a
     * unique value can move from one row to another in a single commit.
     *
     * @param  Plan  $plan
     * @param  bool  $verify  whether to fail when a row is no longer there
     */
    private function execute(Connection $database, string $table, array $plan, bool $verify): void
    {
        $row = function (array $key) use ($database, $table): Builder {
            $query = $database->table($table);

            foreach ($key as $column => $value) {
                $query->where($column, '=', $value);
            }

            return $query;
        };

        foreach ($plan['deletes'] as $key) {
            if ($row($key)->delete() === 0 && $verify) {
                throw new NotFoundHttpException('A row to delete no longer exists. Nothing was changed. Refresh the table.');
            }
        }

        foreach ($plan['updates'] as $update) {
            $changed = $row($update['key'])->update($update['values']);

            // MySQL reports 0 for unchanged values, so look for the row itself.
            // An edited key column is looked up under its new value.
            if ($changed === 0 && $verify && ! $row([...$update['key'], ...array_intersect_key($update['values'], $update['key'])])->exists()) {
                throw new NotFoundHttpException('A row to update no longer exists. Nothing was changed. Refresh the table.');
            }
        }

        foreach ($plan['inserts'] as $values) {
            $values === []
                ? $database->insert($database->getQueryGrammar()->compileInsert($database->table($table), []))
                : $database->table($table)->insert($values);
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

        $primaryKey = $this->key($keyColumns, $primaryKey);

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
            throw new InvalidArgumentException($this->connections->errorText($e, $connection, 'Update failed'));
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
}
