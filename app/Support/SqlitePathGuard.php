<?php

namespace App\Support;

use App\Exceptions\DatabaseConnectionException;

/**
 * Restricts which files a SQLite connection may open.
 */
class SqlitePathGuard
{
    /**
     * Return the canonical path of an allowed SQLite file.
     *
     * @throws DatabaseConnectionException
     */
    public function resolve(string $path): string
    {
        $resolved = realpath($path);

        if ($resolved === false || ! is_file($resolved)) {
            throw new DatabaseConnectionException('SQLite database file not found.');
        }

        if (! config('tabstack.allow_app_database') && $this->isAppDatabase($resolved)) {
            throw new DatabaseConnectionException('Connecting to the application database is not allowed.');
        }

        $allowed = (array) config('tabstack.sqlite_allowed_dirs');

        if ($allowed !== [] && ! $this->isInside($resolved, $allowed)) {
            throw new DatabaseConnectionException('SQLite database is outside the allowed directories.');
        }

        return $resolved;
    }

    private function isAppDatabase(string $resolved): bool
    {
        $names = ['sqlite', (string) config('database.default')];

        foreach (array_unique($names) as $name) {
            if (config("database.connections.{$name}.driver") !== 'sqlite') {
                continue;
            }

            $appPath = realpath((string) config("database.connections.{$name}.database"));

            if ($appPath !== false && $this->normalize($appPath) === $this->normalize($resolved)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $directories
     */
    private function isInside(string $resolved, array $directories): bool
    {
        foreach ($directories as $directory) {
            $real = realpath($directory);

            if ($real === false) {
                continue;
            }

            $prefix = rtrim($this->normalize($real), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

            if (str_starts_with($this->normalize($resolved), $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $path): string
    {
        return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($path) : $path;
    }
}
