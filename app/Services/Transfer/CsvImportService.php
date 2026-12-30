<?php

namespace App\Services\Transfer;

use App\Models\DatabaseConnection;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use PDOException;

class CsvImportService
{
    /** Names accepted for tables and columns this import creates. */
    public const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    private const PREVIEW_ROWS = 10;

    public function __construct(
        private readonly TransferConnection $transfer,
        private readonly CsvReader $reader,
    ) {}

    /**
     * Header, sample rows and a suggested type for each column.
     *
     * @return array{delimiter: string, columns: list<array{name: string, type: string}>, rows: list<list<string>>, total: int}
     */
    public function preview(string $content, ?string $delimiter, bool $header, string $encoding): array
    {
        $content = $this->decode($content, $encoding);
        $delimiter ??= $this->reader->detectDelimiter($content);

        $names = [];
        $types = [];
        $rows = [];
        $total = 0;

        foreach ($this->reader->records($content, CsvExportService::DELIMITERS[$delimiter]) as $fields) {
            $values = array_column($fields, 0);

            if ($names === []) {
                $names = $header ? $values : array_map(fn (int $i) => 'column_'.($i + 1), array_keys($values));
                $types = array_fill(0, count($names), null);

                if ($header) {
                    continue;
                }
            }

            foreach ($types as $i => $type) {
                $types[$i] = $this->widen($type, $values[$i] ?? '');
            }

            if (count($rows) < self::PREVIEW_ROWS) {
                $rows[] = $values;
            }

            $total++;
        }

        return [
            'delimiter' => $delimiter,
            'columns' => array_map(
                fn (string $name, ?string $type) => ['name' => $name, 'type' => $type ?? 'text'],
                $names,
                $types,
            ),
            'rows' => $rows,
            'total' => $total,
        ];
    }

    /**
     * Load a CSV into an existing table, or into a new one. All rows are
     * imported, or none.
     *
     * @param  array{table: string, create: bool, if_exists: 'fail'|'replace', add_id: bool, columns: list<array{index: int, name: string, type?: string}>, delimiter: string, header: bool, encoding: string, null_as: string, mode: 'insert'|'skip'|'update', empty_table: bool}  $options
     * @return array{imported: int, table: string}
     */
    public function import(DatabaseConnection $connection, string $content, array $options): array
    {
        $content = $this->decode($content, $options['encoding']);
        $columns = $options['columns'];
        $names = array_column($columns, 'name');

        if ($columns === []) {
            throw new InvalidArgumentException('Choose at least one column to import.');
        }

        if (count(array_unique(array_map(strtolower(...), $names))) !== count($names)) {
            throw new InvalidArgumentException('Two CSV columns are mapped to the same table column.');
        }

        // Read everything once first: a broken file must not empty or drop a table.
        $widest = max(array_column($columns, 'index'));
        $total = 0;
        $width = null;

        foreach ($this->rows($content, $options) as $line => $fields) {
            $width ??= count($fields);

            if (count($fields) !== $width || count($fields) <= $widest) {
                throw new InvalidArgumentException("Line {$line} has ".count($fields)." fields, expected {$width}. Check the delimiter.");
            }

            $total++;
        }

        $database = $this->transfer->open($connection);

        try {
            $exists = in_array($options['table'], $this->transfer->tables($database), true);
            $options['create']
                ? $this->checkNewTable($options, $exists)
                : $this->checkExistingTable($database, $options, $exists);

            $created = false;

            $prepare = function () use ($database, $options, $content, $exists, &$created): void {
                if ($options['create']) {
                    if ($exists) {
                        $database->getSchemaBuilder()->drop($options['table']);
                    }

                    $this->createTable($database, $content, $options);
                    $created = true;
                } elseif ($options['empty_table']) {
                    // DELETE, not TRUNCATE: it can be rolled back.
                    $database->table($options['table'])->delete();
                }
            };

            // MySQL commits DROP and CREATE TABLE at once, which would end the
            // transaction, so there they run before it.
            $ddlFirst = $options['create'] && $connection->driver === 'mysql';

            // Without strict mode MySQL silently turns bad values into 0 or ''.
            if ($connection->driver === 'mysql') {
                $database->statement("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES')");
            }

            try {
                if ($ddlFirst) {
                    $prepare();
                }

                $database->transaction(function () use ($database, $options, $content, $prepare, $ddlFirst): void {
                    if (! $ddlFirst) {
                        $prepare();
                    }

                    $this->insert($database, $content, $options);
                });
            } catch (PDOException|InvalidArgumentException $e) {
                if ($created && $ddlFirst) {
                    $database->getSchemaBuilder()->dropIfExists($options['table']);
                }

                throw $e;
            }

            return ['imported' => $total, 'table' => $options['table']];
        } catch (PDOException $e) {
            throw $this->transfer->failure($e, $connection);
        }
    }

    private function decode(string $content, string $encoding): string
    {
        if ($encoding === 'windows-1252') {
            return mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidArgumentException('The file is not valid UTF-8. Choose the Windows-1252 encoding.');
        }

        return $content;
    }

    /**
     * Data records without the header.
     *
     * @param  array{delimiter: string, header: bool}  $options
     * @return Generator<int, list<array{0: string, 1: bool}>>
     */
    private function rows(string $content, array $options): Generator
    {
        $skip = $options['header'];

        foreach ($this->reader->records($content, CsvExportService::DELIMITERS[$options['delimiter']]) as $line => $fields) {
            if ($skip) {
                $skip = false;

                continue;
            }

            yield $line => $fields;
        }
    }

    /**
     * @param  array{table: string, if_exists: string, columns: list<array{index: int, name: string, type?: string}>}  $options
     */
    private function checkNewTable(array $options, bool $exists): void
    {
        foreach ([$options['table'], ...array_column($options['columns'], 'name')] as $name) {
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException("\"{$name}\" is not a valid name. Use letters, digits and underscores, starting with a letter or underscore.");
            }
        }

        if ($exists && $options['if_exists'] !== 'replace') {
            throw new InvalidArgumentException('A table with this name already exists. Choose "drop and recreate", or another name.');
        }
    }

    /**
     * @param  array{table: string, columns: list<array{index: int, name: string, type?: string}>, mode: string}  $options
     */
    private function checkExistingTable(Connection $database, array $options, bool $exists): void
    {
        if (! $exists) {
            throw new InvalidArgumentException('Unknown table.');
        }

        $known = array_column($database->getSchemaBuilder()->getColumns($options['table']), 'name');
        $names = array_column($options['columns'], 'name');

        if ($unknown = array_diff($names, $known)) {
            throw new InvalidArgumentException('Unknown column: '.implode(', ', $unknown));
        }

        if ($options['mode'] === 'update') {
            $key = $this->primaryKey($database, $options['table']);

            if ($key === [] || array_diff($key, $names) !== []) {
                throw new InvalidArgumentException('Updating existing rows needs a primary key, with all its columns mapped.');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function primaryKey(Connection $database, string $table): array
    {
        $primary = collect($database->getSchemaBuilder()->getIndexes($table))->firstWhere('primary', true);

        return $primary['columns'] ?? [];
    }

    /**
     * @param  array{table: string, add_id: bool, columns: list<array{index: int, name: string, type?: string}>, delimiter: string, header: bool, null_as: string}  $options
     */
    private function createTable(Connection $database, string $content, array $options): void
    {
        // Sizes come from the whole file, not only from the preview rows.
        $sizes = [];

        foreach ($this->rows($content, $options) as $fields) {
            foreach ($options['columns'] as $i => $column) {
                [$whole, $fraction] = explode('.', ltrim($fields[$column['index']][0], '-').'.');
                $sizes[$i] = [max($sizes[$i][0] ?? 1, strlen($whole)), max($sizes[$i][1] ?? 0, strlen($fraction))];
            }
        }

        $database->getSchemaBuilder()->create($options['table'], function (Blueprint $table) use ($options, $sizes): void {
            $hasId = in_array('id', array_map(strtolower(...), array_column($options['columns'], 'name')), true);

            if ($options['add_id'] && ! $hasId) {
                $table->id();
            }

            foreach ($options['columns'] as $i => $column) {
                [$whole, $scale] = $sizes[$i] ?? [1, 0];

                $definition = match (true) {
                    ($column['type'] ?? 'text') === 'integer' => $table->bigInteger($column['name']),
                    ($column['type'] ?? 'text') === 'decimal' && $whole + $scale <= 65 && $scale <= 30 => $table->decimal($column['name'], $whole + $scale, $scale),
                    default => $table->longText($column['name']),
                };

                $definition->nullable();
            }
        });
    }

    /**
     * @param  array{table: string, create: bool, columns: list<array{index: int, name: string, type?: string}>, delimiter: string, header: bool, null_as: string, mode: string}  $options
     */
    private function insert(Connection $database, string $content, array $options): void
    {
        $names = array_column($options['columns'], 'name');
        $key = $options['mode'] === 'update'
            ? array_filter($this->primaryKey($database, $options['table']), fn (string $column) => $column !== '')
            : [];
        // A new table is empty, so its rows are always plain inserts.
        $mode = $options['create'] ? 'insert' : $options['mode'];
        $marker = CsvExportService::NULL_VALUES[$options['null_as']] ?? null;
        // Stays under every driver's bound-parameter limit.
        $size = max(1, intdiv(900, count($names)));

        foreach ($this->chunks($this->rows($content, $options), $size) as $chunk) {
            $batch = [];

            foreach ($chunk as $fields) {
                $row = [];

                foreach ($options['columns'] as $column) {
                    [$text, $quoted] = $fields[$column['index']];
                    $typed = $options['create'] && ($column['type'] ?? 'text') !== 'text';

                    $row[$column['name']] = (! $quoted && $text === $marker) || ($typed && $text === '') ? null : $text;
                }

                $batch[] = $row;
            }

            $query = $database->table($options['table']);

            try {
                match (true) {
                    $mode === 'skip' => $query->insertOrIgnore($batch),
                    // checkExistingTable() has already required a primary key.
                    $mode === 'update' && $key !== [] => $query->upsert($batch, array_values($key), array_values(array_diff($names, $key)) ?: array_values($key)),
                    default => $query->insert($batch),
                };
            } catch (PDOException $e) {
                $detail = (string) strtok(($e->getPrevious() ?? $e)->getMessage(), "\r\n");
                $lines = array_key_first($chunk).'–'.array_key_last($chunk);

                throw new InvalidArgumentException("Lines {$lines} were rejected, nothing was imported. {$detail}");
            }
        }
    }

    /**
     * Records in groups, still keyed by their line numbers.
     *
     * @param  Generator<int, list<array{0: string, 1: bool}>>  $records
     * @return Generator<int, non-empty-array<int, list<array{0: string, 1: bool}>>>
     */
    private function chunks(Generator $records, int $size): Generator
    {
        $chunk = [];

        foreach ($records as $line => $fields) {
            $chunk[$line] = $fields;

            if (count($chunk) >= $size) {
                yield $chunk;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /** Narrowest type that still holds every value seen so far. */
    private function widen(?string $type, string $value): ?string
    {
        if ($value === '' || $value === 'NULL' || $value === '\\N' || $type === 'text') {
            return $type;
        }

        // Leading zeros (postcodes, phone numbers) must stay text.
        if (preg_match('/^-?(0|[1-9]\d{0,17})$/', $value) === 1) {
            return $type ?? 'integer';
        }

        return preg_match('/^-?(0|[1-9]\d{0,34})\.\d{1,30}$/', $value) === 1 ? 'decimal' : 'text';
    }
}
