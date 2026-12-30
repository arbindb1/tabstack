<?php

namespace App\Services\Transfer;

use App\Models\DatabaseConnection;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

class CsvExportService
{
    public const DELIMITERS = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'];

    public const NULL_VALUES = ['empty' => '', 'null' => 'NULL', 'backslash_n' => '\\N'];

    public function __construct(private readonly TransferConnection $transfer) {}

    /**
     * Write one table to a temporary CSV file and return its path.
     *
     * @param  array{delimiter: string, header: bool, null_as: string, bom: bool, crlf: bool, quote_all: bool, escape_formulas: bool}  $options
     */
    public function export(DatabaseConnection $connection, string $table, array $options): string
    {
        $database = $this->transfer->open($connection);

        try {
            if (! in_array($table, $this->transfer->tables($database), true)) {
                throw new InvalidArgumentException('Unknown table.');
            }

            $driver = $connection->driver;
            $columns = array_column($database->getSchemaBuilder()->getColumns($table), 'name');
            $names = implode(', ', array_map(fn (string $column) => TransferConnection::quoteName($driver, $column), $columns));
            $pdo = $database->getPdo();

            if ($driver === 'mysql') {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }

            $statement = $pdo->query("SELECT {$names} FROM ".TransferConnection::quoteName($driver, $table));
            $path = tempnam(sys_get_temp_dir(), 'tscsv');
            $handle = $path === false ? false : fopen($path, 'wb');

            if ($statement === false || $path === false || $handle === false) {
                throw new RuntimeException('Could not create the CSV file.');
            }

            if ($options['bom']) {
                fwrite($handle, "\xEF\xBB\xBF");
            }

            if ($options['header']) {
                fwrite($handle, $this->line($columns, $options));
            }

            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                fwrite($handle, $this->line($row, $options));
            }

            fclose($handle);
            $statement->closeCursor();

            return $path;
        } catch (PDOException $e) {
            throw $this->transfer->failure($e, $connection);
        }
    }

    /**
     * @param  array<int, mixed>  $values
     * @param  array{delimiter: string, header: bool, null_as: string, bom: bool, crlf: bool, quote_all: bool, escape_formulas: bool}  $options
     */
    private function line(array $values, array $options): string
    {
        $delimiter = self::DELIMITERS[$options['delimiter']];
        $fields = [];

        foreach ($values as $value) {
            if ($value === null) {
                // Never quoted, so that it differs from the text "NULL".
                $fields[] = self::NULL_VALUES[$options['null_as']];

                continue;
            }

            $text = match (true) {
                is_resource($value) => '0x'.bin2hex((string) stream_get_contents($value)),
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };

            if (! mb_check_encoding($text, 'UTF-8')) {
                $text = '0x'.bin2hex($text);
            }

            // Spreadsheets run cells that start with these as formulas.
            if ($options['escape_formulas'] && ! is_numeric($text) && preg_match('/^[=+\-@\t\r]/', $text)) {
                $text = "'".$text;
            }

            $quote = $options['quote_all']
                || $text === ''
                || $text === self::NULL_VALUES[$options['null_as']]
                || strpbrk($text, $delimiter."\"\r\n") !== false
                || $text !== trim($text);

            $fields[] = $quote ? '"'.str_replace('"', '""', $text).'"' : $text;
        }

        return implode($delimiter, $fields).($options['crlf'] ? "\r\n" : "\n");
    }
}
