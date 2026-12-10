<?php

namespace App\Services;

use App\Exceptions\DestructiveQueryException;
use App\Models\DatabaseConnection;
use InvalidArgumentException;
use PDO;
use PDOException;

class QueryExecutionService
{
    public function __construct(private readonly DynamicConnectionService $connections) {}

    /**
     * Run a single raw SQL statement against a saved connection and time it.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, row_count: int, elapsed_ms: float}
     *
     * @throws DestructiveQueryException when a destructive statement is not confirmed
     * @throws InvalidArgumentException when the statement is rejected or fails
     */
    public function run(DatabaseConnection $connection, string $sql, bool $confirmed = false): array
    {
        $sql = trim($sql);
        $code = $this->maskLiteralsAndComments($sql, $connection->driver);

        if (trim($code, " \t\r\n;") === '') {
            throw new InvalidArgumentException('No SQL statement to execute.');
        }

        if ($this->containsMultipleStatements($code)) {
            throw new InvalidArgumentException('Only a single SQL statement may be executed at a time.');
        }

        if (! $confirmed && ($reason = $this->destructiveReason($code)) !== null) {
            throw new DestructiveQueryException($reason);
        }

        try {
            $pdo = $this->connections->connect($connection)->getPdo();

            $start = microtime(true);

            $statement = $pdo->prepare($sql);
            $statement->execute();

            $elapsedMs = round((microtime(true) - $start) * 1000, 2);

            if ($statement->columnCount() > 0) {
                $rows = array_values($statement->fetchAll(PDO::FETCH_ASSOC));

                return [
                    'columns' => $rows === [] ? [] : array_map(strval(...), array_keys($rows[0])),
                    'rows' => $rows,
                    'row_count' => count($rows),
                    'elapsed_ms' => $elapsedMs,
                ];
            }

            return [
                'columns' => [],
                'rows' => [],
                'row_count' => $statement->rowCount(),
                'elapsed_ms' => $elapsedMs,
            ];
        } catch (PDOException $e) {
            throw new InvalidArgumentException($this->sanitizedError($e));
        }
    }

    /**
     * SQLSTATE and the first line of the driver message. Later lines can echo
     * the statement back (PostgreSQL does).
     */
    protected function sanitizedError(PDOException $e): string
    {
        $state = $e->errorInfo[0] ?? $e->getCode();
        $message = strtok((string) ($e->errorInfo[2] ?? 'Query execution failed'), "\r\n");

        return "SQLSTATE[{$state}]: {$message}";
    }

    /**
     * Replace comments with spaces and quoted strings/identifiers with "?", so
     * that only real SQL syntax is left to inspect.
     */
    protected function maskLiteralsAndComments(string $sql, string $driver): string
    {
        $mysql = $driver === 'mysql';
        $pgsql = $driver === 'pgsql';
        $length = strlen($sql);
        $code = '';
        $executableComment = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if (($char === '-' && $next === '-' && (! $mysql || ($sql[$i + 2] ?? ' ') <= ' '))
                || ($mysql && $char === '#')) {
                $i += strcspn($sql, "\r\n", $i) - 1;
                $code .= ' ';
            } elseif ($mysql && $char === '/' && preg_match('/\G\/\*M?!\d*/', $sql, $match, 0, $i)) {
                // MySQL runs the contents of /*! ... */, so keep them.
                $executableComment = true;
                $i += strlen($match[0]) - 1;
                $code .= ' ';
            } elseif ($executableComment && $char === '*' && $next === '/') {
                $executableComment = false;
                $i++;
                $code .= ' ';
            } elseif ($char === '/' && $next === '*') {
                $depth = 1;

                for ($i += 2; $i < $length; $i++) {
                    $pair = substr($sql, $i, 2);

                    if ($pair === '*/') {
                        $i++;

                        if (--$depth === 0) {
                            break;
                        }
                    } elseif ($pgsql && $pair === '/*') {
                        // PostgreSQL block comments nest.
                        $i++;
                        $depth++;
                    }
                }

                $code .= ' ';
            } elseif ($char === "'" || $char === '"' || $char === '`' || ($char === '[' && $driver === 'sqlite')) {
                $close = $char === '[' ? ']' : $char;
                $escapes = ($mysql && $char !== '`')
                    || ($pgsql && $char === "'" && preg_match('/(?<![\w$])e$/i', substr($sql, 0, $i)));

                for ($i++; $i < $length && $sql[$i] !== $close; $i++) {
                    if ($escapes && $sql[$i] === '\\') {
                        $i++;
                    }
                }

                $code .= ' ? ';
            } elseif ($pgsql && $char === '$' && ! preg_match('/[\w$]$/', substr($sql, 0, $i))
                && preg_match('/\G\$(?:[A-Za-z_]\w*)?\$/', $sql, $match, 0, $i)) {
                $end = strpos($sql, $match[0], $i + strlen($match[0]));
                $i = $end === false ? $length : $end + strlen($match[0]) - 1;
                $code .= ' ? ';
            } else {
                $code .= $char;
            }
        }

        return $code;
    }

    /**
     * Detect more than one statement in masked SQL.
     */
    protected function containsMultipleStatements(string $code): bool
    {
        return count(array_filter(explode(';', $code), fn (string $part) => trim($part) !== '')) > 1;
    }

    /**
     * Why a masked statement needs confirmation, or null if it does not.
     */
    protected function destructiveReason(string $code): ?string
    {
        preg_match_all('/[A-Za-z_][\w$]*|[()]/', strtoupper($code), $matches);

        $tokens = $matches[0];
        $words = array_values(array_diff($tokens, ['(', ')']));
        $first = $words[0] ?? '';

        if (in_array($first, ['DROP', 'TRUNCATE', 'ALTER'], true)) {
            return "{$first} statements permanently change the database.";
        }

        // EXPLAIN ANALYZE really executes the statement it explains.
        $analyzes = $first === 'EXPLAIN' && array_intersect($words, ['ANALYZE', 'ANALYSE']) !== [];

        foreach ($tokens as $i => $token) {
            if ($token !== 'DELETE' && $token !== 'UPDATE') {
                continue;
            }

            $startsStatement = $i === 0
                || $tokens[$i - 1] === '('
                || ($first === 'WITH' && $tokens[$i - 1] === ')')
                || $analyzes;

            if ($startsStatement && ! $this->hasWhereClause(array_slice($tokens, $i + 1))) {
                return "{$token} without a WHERE clause affects every row.";
            }
        }

        return null;
    }

    /**
     * Look for WHERE at the statement's own depth, not inside a subquery.
     *
     * @param  list<string>  $tokens
     */
    private function hasWhereClause(array $tokens): bool
    {
        $depth = 0;

        foreach ($tokens as $token) {
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth < 0) {
                break;
            }

            if ($depth === 0 && $token === 'WHERE') {
                return true;
            }
        }

        return false;
    }
}
