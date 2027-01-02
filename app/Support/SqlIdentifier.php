<?php

namespace App\Support;

/**
 * Quoting for table and column names that must appear in a statement. Names
 * are checked against the database's own list before they get here.
 */
class SqlIdentifier
{
    /** Names accepted for tables and columns that TabStack itself creates. */
    public const NEW_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    public static function quote(string $driver, string $name): string
    {
        return $driver === 'mysql'
            ? '`'.str_replace('`', '``', $name).'`'
            : '"'.str_replace('"', '""', $name).'"';
    }

    public static function isValidNewName(string $name): bool
    {
        return preg_match(self::NEW_NAME_PATTERN, $name) === 1;
    }
}
