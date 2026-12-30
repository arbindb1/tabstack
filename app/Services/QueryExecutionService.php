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

        if ($connection->driver === 'sqlite' && $this->attachesDatabase($code)) {
            throw new InvalidArgumentException('ATTACH is not allowed on SQLite connections.');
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
     * The same checks run() applies, for statements executed elsewhere.
     *
     * @return array{forbidden: ?string, destructive: ?string}
     */
    public function inspect(string $sql, string $driver): array
    {
        $code = $this->maskLiteralsAndComments(trim($sql), $driver);

        return [
            'forbidden' => $driver === 'sqlite' && $this->attachesDatabase($code)
                ? 'ATTACH is not allowed on SQLite connections.'
                : null,
            'destructive' => $this->destructiveReason($code),
        ];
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
     * Replace comments with spaces and quoted strings/identifiers with "?" plus
     * a hex fingerprint, so that only real SQL syntax is left to inspect.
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

                for ($start = $i++; $i < $length && $sql[$i] !== $close; $i++) {
                    if ($escapes && $sql[$i] === '\\') {
                        $i++;
                    }
                }

                $code .= $this->literalToken(substr($sql, $start, $i - $start + 1));
            } elseif ($pgsql && $char === '$' && ! preg_match('/[\w$]$/', substr($sql, 0, $i))
                && preg_match('/\G\$(?:[A-Za-z_]\w*)?\$/', $sql, $match, 0, $i)) {
                $end = strpos($sql, $match[0], $i + strlen($match[0]));
                $start = $i;
                $i = $end === false ? $length : $end + strlen($match[0]) - 1;
                $code .= $this->literalToken(substr($sql, $start, $i - $start + 1));
            } else {
                $code .= $char;
            }
        }

        return $code;
    }

    private function literalToken(string $literal): string
    {
        return ' ?'.bin2hex($literal).' ';
    }

    /**
     * Detect more than one statement in masked SQL.
     */
    protected function containsMultipleStatements(string $code): bool
    {
        return count(array_filter(explode(';', $code), fn (string $part) => trim($part) !== '')) > 1;
    }

    /**
     * Whether a masked SQLite statement is an ATTACH. It would open (or create)
     * a file without going through SqlitePathGuard.
     */
    protected function attachesDatabase(string $code): bool
    {
        preg_match_all('/\?[0-9a-f]*|[A-Za-z_][\w$]*/', $code, $matches);

        $words = array_map(strtoupper(...), $matches[0]);

        while (in_array($words[0] ?? '', ['EXPLAIN', 'QUERY', 'PLAN'], true)) {
            array_shift($words);
        }

        return ($words[0] ?? '') === 'ATTACH';
    }

    /**
     * Why a masked statement needs confirmation, or null if it does not.
     *
     * This is a pattern-based safety prompt, not a SQL parser or a security
     * boundary.
     */
    protected function destructiveReason(string $code): ?string
    {
        preg_match_all('/\?[0-9A-F]*|[A-Z_][\w$]*|\d+(?:\.\d+)?|<>|!=|<=|>=|==|&&|\|\||\S/', strtoupper($code), $matches);

        $all = $matches[0];

        // Words and parentheses only, with their positions in $all.
        $syntax = preg_grep('/^[A-Z_()]/', $all) ?: [];
        $positions = array_keys($syntax);
        $tokens = array_values($syntax);
        $words = array_values(array_diff($tokens, ['(', ')']));
        $first = $words[0] ?? '';

        if (in_array($first, ['DROP', 'TRUNCATE', 'ALTER'], true)) {
            return "{$first} statements permanently change the database.";
        }

        if ($first === 'ATTACH') {
            return 'ATTACH statements open another database.';
        }

        if ($first === 'VACUUM' && in_array('INTO', $words, true)) {
            return 'VACUUM INTO writes a copy of the database to a file.';
        }

        if (array_slice($words, 0, 3) === ['CREATE', 'OR', 'REPLACE']) {
            return 'CREATE OR REPLACE overwrites an existing object.';
        }

        // EXPLAIN ANALYZE really executes the statement it explains.
        $analyzes = $first === 'EXPLAIN' && array_intersect($words, ['ANALYZE', 'ANALYSE']) !== [];

        foreach ($tokens as $i => $token) {
            if (! in_array($token, ['DELETE', 'UPDATE', 'REPLACE'], true)) {
                continue;
            }

            $startsStatement = $i === 0
                || $tokens[$i - 1] === '('
                || ($first === 'WITH' && $tokens[$i - 1] === ')')
                || $analyzes;

            if ($token === 'REPLACE') {
                // INSERT OR REPLACE and UPDATE OR REPLACE; not the replace() function.
                $conflictClause = $i > 0 && $tokens[$i - 1] === 'OR';

                if (($startsStatement || $conflictClause) && ($tokens[$i + 1] ?? '') !== '(') {
                    return 'REPLACE overwrites existing rows.';
                }

                continue;
            }

            if (! $startsStatement) {
                continue;
            }

            $predicate = $this->whereClause(array_slice($all, $positions[$i] + 1));

            if ($predicate === null) {
                return "{$token} without a WHERE clause affects every row.";
            }

            if ($this->isAlwaysTrue($predicate)) {
                return "{$token} with an always-true WHERE clause affects every row.";
            }
        }

        return null;
    }

    /**
     * The condition of the WHERE at the statement's own depth (not one inside a
     * subquery), or null when there is none.
     *
     * @param  list<string>  $tokens
     * @return list<string>|null
     */
    private function whereClause(array $tokens): ?array
    {
        $depth = 0;
        $predicate = null;

        foreach ($tokens as $token) {
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth < 0 || ($depth === 0 && in_array($token, [';', 'RETURNING', 'ORDER', 'LIMIT'], true))) {
                break;
            }

            if ($predicate !== null) {
                $predicate[] = $token;
            } elseif ($depth === 0 && $token === 'WHERE') {
                $predicate = [];
            }
        }

        return $predicate;
    }

    /**
     * Recognise trivial tautologies such as 1=1, TRUE, id = id or x OR 1=1.
     *
     * @param  list<string>  $tokens
     */
    private function isAlwaysTrue(array $tokens): bool
    {
        while ($this->isWrapped($tokens)) {
            $tokens = array_slice($tokens, 1, -1);
        }

        $any = $this->splitTopLevel($tokens, ['OR', '||']);

        if (count($any) > 1) {
            return array_filter($any, $this->isAlwaysTrue(...)) !== [];
        }

        $all = $this->splitTopLevel($tokens, ['AND', '&&']);

        if (count($all) > 1) {
            return count(array_filter($all, $this->isAlwaysTrue(...))) === count($all);
        }

        if (count($tokens) === 1) {
            return $tokens[0] === 'TRUE' || (is_numeric($tokens[0]) && (float) $tokens[0] !== 0.0);
        }

        if ($tokens === ['NOT', 'FALSE'] || $tokens === ['NOT', '0']) {
            return true;
        }

        $comparisons = array_keys(array_intersect($tokens, ['=', '==', '<>', '!=', '<', '>', '<=', '>=']));

        if (count($comparisons) !== 1) {
            return false;
        }

        $operator = $tokens[$comparisons[0]];
        $left = implode(' ', array_slice($tokens, 0, $comparisons[0]));
        $right = implode(' ', array_slice($tokens, $comparisons[0] + 1));

        if (is_numeric($left) && is_numeric($right)) {
            $order = (float) $left <=> (float) $right;

            return match ($operator) {
                '=', '==' => $order === 0,
                '<>', '!=' => $order !== 0,
                '<' => $order < 0,
                '>' => $order > 0,
                '<=' => $order <= 0,
                default => $order >= 0,
            };
        }

        return $left !== '' && $left !== 'NULL' && $left === $right && in_array($operator, ['=', '==', '<=', '>='], true);
    }

    /**
     * Whether one pair of parentheses encloses the whole expression.
     *
     * @param  list<string>  $tokens
     */
    private function isWrapped(array $tokens): bool
    {
        if (($tokens[0] ?? '') !== '(') {
            return false;
        }

        $depth = 0;

        foreach ($tokens as $i => $token) {
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $i === count($tokens) - 1;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $operators
     * @return list<list<string>>
     */
    private function splitTopLevel(array $tokens, array $operators): array
    {
        $depth = 0;
        $parts = [];
        $part = [];

        foreach ($tokens as $token) {
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0 && in_array($token, $operators, true)) {
                $parts[] = $part;
                $part = [];
            } else {
                $part[] = $token;
            }
        }

        return [...$parts, $part];
    }
}
