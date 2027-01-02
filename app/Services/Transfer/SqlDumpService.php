<?php

namespace App\Services\Transfer;

use App\Models\DatabaseConnection;
use Closure;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Writes tables of a saved connection to a .sql dump file.
 *
 * Views, routines and server settings are not included.
 */
class SqlDumpService
{
    public function __construct(private readonly TransferConnection $transfer) {}

    /**
     * Build the dump in a temporary file and return its path. The caller owns
     * the file. Nothing is returned unless the whole dump succeeded.
     *
     * @param  list<string>  $tables  empty means every table
     * @param  array{content: 'both'|'structure'|'data', drop_if_exists: bool, if_not_exists: bool, insert_mode: 'insert'|'ignore', batch_size: int, transaction: bool, disable_foreign_keys: bool, gzip: bool}  $options
     */
    public function dump(DatabaseConnection $connection, array $tables, array $options): string
    {
        $database = $this->transfer->open($connection);

        try {
            $available = $this->transfer->tables($database);
            $tables = $tables === [] ? $available : array_values(array_unique($tables));

            if ($unknown = array_diff($tables, $available)) {
                throw new InvalidArgumentException('Unknown table: '.implode(', ', $unknown));
            }

            $tables = $this->dependencyOrder($database, $tables);

            $path = tempnam(sys_get_temp_dir(), 'tsdump');
            $handle = $path === false ? false : ($options['gzip'] ? gzopen($path, 'wb6') : fopen($path, 'wb'));

            if ($path === false || $handle === false) {
                throw new RuntimeException('Could not create a temporary file for the dump.');
            }

            $write = function (string $text) use ($handle, $options): void {
                $options['gzip'] ? gzwrite($handle, $text) : fwrite($handle, $text);
            };

            try {
                $this->write($database, $connection, $tables, $options, $write);
            } catch (Throwable $e) {
                $options['gzip'] ? gzclose($handle) : fclose($handle);
                @unlink($path);

                throw $e;
            }

            $options['gzip'] ? gzclose($handle) : fclose($handle);

            return $path;
        } catch (PDOException $e) {
            throw $this->transfer->failure($e, $connection);
        }
    }

    /**
     * The statements that recreate one table: CREATE TABLE, then its indexes,
     * triggers and foreign keys.
     */
    public function createStatement(DatabaseConnection $connection, string $table): string
    {
        $database = $this->transfer->open($connection);

        try {
            if (! in_array($table, $this->transfer->tables($database), true)) {
                throw new InvalidArgumentException('Unknown table.');
            }

            $definition = match ($connection->driver) {
                'mysql' => $this->mysqlDefinition($database, $table, false),
                'sqlite' => $this->sqliteDefinition($database, $table, false),
                default => $this->pgsqlDefinition($database, $table, false),
            };

            return implode("\n\n", array_map(
                fn (string $statement) => $statement.';',
                [...$definition['before'], ...$definition['after']],
            ));
        } catch (PDOException $e) {
            throw $this->transfer->failure($e, $connection);
        }
    }

    /**
     * @param  list<string>  $tables
     * @param  array{content: 'both'|'structure'|'data', drop_if_exists: bool, if_not_exists: bool, insert_mode: 'insert'|'ignore', batch_size: int, transaction: bool, disable_foreign_keys: bool, gzip: bool}  $options
     * @param  Closure(string): void  $write
     */
    private function write(Connection $database, DatabaseConnection $connection, array $tables, array $options, Closure $write): void
    {
        $driver = $connection->driver;
        $structure = $options['content'] !== 'data';
        $data = $options['content'] !== 'structure';
        $pdo = $database->getPdo();

        $write("-- TabStack SQL dump\n");
        $write("-- Driver: {$driver}\n");
        $write('-- Created: '.now()->toIso8601String()."\n\n");

        if ($driver === 'mysql') {
            $write("SET NAMES utf8mb4;\n");
            $write("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
        }

        if ($options['disable_foreign_keys'] && $driver !== 'pgsql') {
            $write($driver === 'mysql' ? "SET FOREIGN_KEY_CHECKS = 0;\n" : "PRAGMA foreign_keys = OFF;\n");
        }

        if ($options['transaction']) {
            $write($driver === 'mysql' ? "START TRANSACTION;\n" : "BEGIN;\n");
        }

        $write("\n");

        // One transaction, so that all tables are read from the same state.
        $database->beginTransaction();

        try {
            if ($driver === 'pgsql') {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            if ($structure && $options['drop_if_exists']) {
                // Children first, so that foreign keys do not block the drop.
                foreach (array_reverse($tables) as $table) {
                    $write('DROP TABLE IF EXISTS '.TransferConnection::quoteName($driver, $table).";\n");
                }

                $write("\n");
            }

            $deferred = [];

            foreach ($tables as $table) {
                $definition = match ($driver) {
                    'mysql' => $this->mysqlDefinition($database, $table, $options['if_not_exists']),
                    'sqlite' => $this->sqliteDefinition($database, $table, $options['if_not_exists']),
                    default => $this->pgsqlDefinition($database, $table, $options['if_not_exists']),
                };

                if ($structure) {
                    $write('-- Table: '.str_replace(["\r", "\n"], ' ', $table)."\n");

                    foreach ($definition['before'] as $statement) {
                        $write($statement.";\n");
                    }

                    $write("\n");
                }

                if ($data) {
                    $this->writeRows($database, $driver, $table, $options, $write);
                }

                // Indexes, triggers, keys and sequence positions go last.
                $deferred = [
                    ...$deferred,
                    ...($structure ? $definition['after'] : []),
                    ...($data ? $definition['sequences'] : []),
                ];
            }

            foreach ($deferred as $statement) {
                $write($statement.";\n");
            }
        } finally {
            $database->rollBack();
        }

        if ($options['transaction']) {
            $write("\nCOMMIT;\n");
        }

        if ($options['disable_foreign_keys'] && $driver !== 'pgsql') {
            $write($driver === 'mysql' ? "SET FOREIGN_KEY_CHECKS = 1;\n" : "PRAGMA foreign_keys = ON;\n");
        }

        $write("\n-- Dump completed\n");
    }

    /**
     * Referenced tables before the tables that reference them. Cycles keep
     * their original order.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function dependencyOrder(Connection $database, array $tables): array
    {
        $selected = array_flip($tables);
        $seen = [];
        $ordered = [];

        $visit = function (string $table) use (&$visit, &$seen, &$ordered, $selected, $database): void {
            if (isset($seen[$table])) {
                return;
            }

            $seen[$table] = true;

            foreach ($database->getSchemaBuilder()->getForeignKeys($table) as $key) {
                if (isset($selected[$key['foreign_table']])) {
                    $visit($key['foreign_table']);
                }
            }

            $ordered[] = $table;
        };

        foreach ($tables as $table) {
            $visit($table);
        }

        return $ordered;
    }

    /**
     * @param  array{content: 'both'|'structure'|'data', drop_if_exists: bool, if_not_exists: bool, insert_mode: 'insert'|'ignore', batch_size: int, transaction: bool, disable_foreign_keys: bool, gzip: bool}  $options
     * @param  Closure(string): void  $write
     */
    private function writeRows(Connection $database, string $driver, string $table, array $options, Closure $write): void
    {
        $columns = array_values(array_filter(
            $database->getSchemaBuilder()->getColumns($table),
            fn (array $column) => empty($column['generation']),
        ));

        if ($columns === []) {
            return;
        }

        $types = array_map(fn (array $column) => strtolower($column['type_name']), $columns);
        $names = implode(', ', array_map(fn (array $column) => TransferConnection::quoteName($driver, $column['name']), $columns));
        $quoted = TransferConnection::quoteName($driver, $table);
        $ignore = $options['insert_mode'] === 'ignore';

        $verb = match (true) {
            $ignore && $driver === 'mysql' => 'INSERT IGNORE INTO',
            $ignore && $driver === 'sqlite' => 'INSERT OR IGNORE INTO',
            default => 'INSERT INTO',
        };

        $overriding = $driver === 'pgsql' && $this->hasIdentity($database, $table) ? ' OVERRIDING SYSTEM VALUE' : '';
        $head = "{$verb} {$quoted} ({$names}){$overriding} VALUES\n";
        $tail = ($ignore && $driver === 'pgsql' ? "\nON CONFLICT DO NOTHING" : '').";\n";

        $pdo = $database->getPdo();

        if ($driver === 'mysql') {
            // Stream rows instead of holding the whole table in memory.
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        try {
            $statement = $pdo->query("SELECT {$names} FROM {$quoted}");

            if ($statement === false) {
                throw new RuntimeException('Could not read the table.');
            }

            $batch = [];

            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $values = [];

                foreach ($row as $i => $value) {
                    $values[] = $this->literal($pdo, $driver, $types[$i], $value);
                }

                $batch[] = '('.implode(', ', $values).')';

                if (count($batch) >= $options['batch_size']) {
                    $write($head.implode(",\n", $batch).$tail);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $write($head.implode(",\n", $batch).$tail);
            }

            $statement->closeCursor();
            $write("\n");
        } finally {
            if ($driver === 'mysql') {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
        }
    }

    private function literal(PDO $pdo, string $driver, string $type, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_resource($value)) {
            $value = (string) stream_get_contents($value);

            return $this->binaryLiteral($driver, $value);
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? var_export($value, true) : $this->quote($pdo, (string) $value);
        }

        $value = (string) $value;

        // A quoted '1' stored in a BIT column would become its character code.
        if ($driver === 'mysql' && $type === 'bit' && ctype_digit($value)) {
            return $value;
        }

        $binaryType = (bool) preg_match('/blob|binary|bytea|geometry|point|polygon|linestring/', $type);

        if ($value !== '' && ($binaryType && $driver !== 'sqlite' || ! mb_check_encoding($value, 'UTF-8'))) {
            return $this->binaryLiteral($driver, $value);
        }

        if ($driver === 'sqlite' && str_contains($value, "\0")) {
            return 'CAST('.$this->binaryLiteral($driver, $value).' AS TEXT)';
        }

        return $this->quote($pdo, $value);
    }

    private function binaryLiteral(string $driver, string $value): string
    {
        return $driver === 'pgsql'
            ? "'\\x".bin2hex($value)."'::bytea"
            : "X'".bin2hex($value)."'";
    }

    private function quote(PDO $pdo, string $value): string
    {
        $quoted = $pdo->quote($value);

        if ($quoted === false) {
            throw new RuntimeException('Could not quote a value.');
        }

        return $quoted;
    }

    /**
     * @return array{before: list<string>, after: list<string>, sequences: list<string>}
     */
    private function mysqlDefinition(Connection $database, string $table, bool $ifNotExists): array
    {
        $row = (array) $database->selectOne('SHOW CREATE TABLE '.TransferConnection::quoteName('mysql', $table));
        $create = (string) ($row['Create Table'] ?? '');

        if ($ifNotExists) {
            $create = (string) preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $create);
        }

        return ['before' => [$create], 'after' => [], 'sequences' => []];
    }

    /**
     * @return array{before: list<string>, after: list<string>, sequences: list<string>}
     */
    private function sqliteDefinition(Connection $database, string $table, bool $ifNotExists): array
    {
        $objects = $database->select(
            'SELECT type, sql FROM sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY type, name',
            [$table],
        );

        $before = [];
        $after = [];

        foreach ($objects as $object) {
            $sql = (string) $object->sql;

            if ($ifNotExists) {
                $sql = (string) preg_replace('/^(CREATE\s+(?:VIRTUAL\s+|UNIQUE\s+)?(?:TABLE|INDEX|TRIGGER))\s+(?!IF\s)/i', '$1 IF NOT EXISTS ', $sql);
            }

            $object->type === 'table' ? $before[] = $sql : $after[] = $sql;
        }

        return ['before' => $before, 'after' => $after, 'sequences' => []];
    }

    private function hasIdentity(Connection $database, string $table): bool
    {
        return (bool) $database->scalar(
            "SELECT count(*) FROM pg_attribute WHERE attrelid = to_regclass(?) AND attidentity <> '' AND NOT attisdropped",
            [TransferConnection::quoteName('pgsql', $table)],
        );
    }

    /**
     * PostgreSQL has no SHOW CREATE TABLE, so the definition is rebuilt from
     * the catalog.
     *
     * @return array{before: list<string>, after: list<string>, sequences: list<string>}
     */
    private function pgsqlDefinition(Connection $database, string $table, bool $ifNotExists): array
    {
        $quote = fn (string $name) => TransferConnection::quoteName('pgsql', $name);
        $text = fn (string $value) => "'".str_replace("'", "''", $value)."'";
        $regclass = $quote($table);
        $guard = $ifNotExists ? 'IF NOT EXISTS ' : '';
        $tolerate = fn (string $statement) => "DO \$tabstack\$ BEGIN {$statement}; EXCEPTION WHEN duplicate_object OR duplicate_table OR invalid_table_definition THEN NULL; END \$tabstack\$";

        $columns = $database->select(
            'SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS not_null,
                    a.attidentity AS identity, a.attgenerated AS generated, a.atttypid AS type_id,
                    pg_get_expr(d.adbin, d.adrelid) AS default_value
             FROM pg_attribute a
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             WHERE a.attrelid = to_regclass(?) AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum',
            [$regclass],
        );

        $before = [];
        $owned = [];
        $sequences = [];
        $lines = [];

        foreach ($columns as $column) {
            $labels = array_column(array_map(
                fn (object $row) => (array) $row,
                $database->select('SELECT enumlabel FROM pg_enum WHERE enumtypid = ? ORDER BY enumsortorder', [$column->type_id]),
            ), 'enumlabel');

            if ($labels !== []) {
                $values = implode(', ', array_map($text, $labels));
                $before[] = $tolerate("CREATE TYPE {$column->type} AS ENUM ({$values})");
            }

            $line = '    '.$quote($column->name).' '.$column->type;

            if ($column->generated === 's') {
                $line .= " GENERATED ALWAYS AS ({$column->default_value}) STORED";
            } elseif ($column->identity !== '') {
                $line .= ' GENERATED '.($column->identity === 'a' ? 'ALWAYS' : 'BY DEFAULT').' AS IDENTITY';
            } elseif ($column->default_value !== null) {
                $line .= " DEFAULT {$column->default_value}";
            }

            $lines[] = $line.($column->not_null ? ' NOT NULL' : '');

            $isSerial = $column->default_value !== null
                && preg_match("/^nextval\('((?:[^']|'')+)'::regclass\)$/", $column->default_value, $match) === 1;

            if ($isSerial) {
                $sequence = str_replace("''", "'", $match[1]);
                $before[] = "CREATE SEQUENCE IF NOT EXISTS {$sequence}";
                $owned[] = "ALTER SEQUENCE {$sequence} OWNED BY {$regclass}.".$quote($column->name);
            }

            if ($isSerial || $column->identity !== '') {
                $target = $isSerial
                    ? $text($sequence)
                    : 'pg_get_serial_sequence('.$text($regclass).', '.$text($column->name).')';

                $sequences[] = "SELECT setval({$target}, COALESCE((SELECT MAX(".$quote($column->name).") FROM {$regclass}), 0) + 1, false)";
            }
        }

        $constraints = $database->select(
            'SELECT conname AS name, contype AS type, pg_get_constraintdef(oid) AS definition
             FROM pg_constraint
             WHERE conrelid = to_regclass(?) AND contype IN (\'p\', \'u\', \'c\', \'x\', \'f\')
             ORDER BY contype DESC, conname',
            [$regclass],
        );

        $after = [];

        foreach ($constraints as $constraint) {
            $clause = 'CONSTRAINT '.$quote($constraint->name).' '.$constraint->definition;

            if ($constraint->type !== 'f') {
                $lines[] = "    {$clause}";

                continue;
            }

            $statement = "ALTER TABLE {$regclass} ADD {$clause}";
            $after[] = $ifNotExists ? $tolerate($statement) : $statement;
        }

        $before[] = "CREATE TABLE {$guard}{$regclass} (\n".implode(",\n", $lines)."\n)";

        $indexes = $database->select(
            'SELECT pg_get_indexdef(i.indexrelid) AS definition, n.nspname AS schema
             FROM pg_index i
             JOIN pg_class t ON t.oid = i.indrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE i.indrelid = to_regclass(?)
               AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid AND c.conrelid = i.indrelid)
             ORDER BY 1',
            [$regclass],
        );

        $indexStatements = [];

        foreach ($indexes as $index) {
            // Unqualified, so that the dump restores into the current schema.
            $definition = strtr($index->definition, [
                " ON {$index->schema}." => ' ON ',
                ' ON '.$quote($index->schema).'.' => ' ON ',
            ]);

            $indexStatements[] = $ifNotExists
                ? (string) preg_replace('/^(CREATE (?:UNIQUE )?INDEX) /', '$1 IF NOT EXISTS ', $definition)
                : $definition;
        }

        return [
            'before' => $before,
            // Foreign keys may depend on the unique indexes, so indexes first.
            'after' => [...$owned, ...$indexStatements, ...$after],
            'sequences' => $sequences,
        ];
    }
}
