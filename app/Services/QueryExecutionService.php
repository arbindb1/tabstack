<?php

namespace App\Services;

use App\Exceptions\DestructiveQueryException;
use App\Exceptions\ReadOnlyConnectionException;
use App\Models\DatabaseConnection;
use App\Services\Transfer\SqlStatementSplitter;
use App\Support\ResultValue;
use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * @phpstan-type Statement array{sql: string, line: int, code: string}
 * @phpstan-type ResultSet array{columns: list<string>, rows: list<array<string, mixed>>, row_count: int, truncated: bool}
 * @phpstan-type QueryResult array{sql: string, line: int, columns: list<string>, rows: list<array<string, mixed>>, row_count: int, truncated: bool, elapsed_ms: float}
 * @phpstan-type PlanNode array{label: string, detail: ?string, rows: ?float, cost: ?float, warning: ?string, children: list<mixed>}
 */
class QueryExecutionService
{
    /** Rows of one result set a run may return; the first is the fewest. */
    public const ROW_LIMITS = [100, 500, 1000, 5000];

    public const DEFAULT_ROW_LIMIT = 1000;

    /** Statements one run may hold. Longer scripts belong in an import. */
    public const MAX_STATEMENTS = 500;

    /** Name of the PostgreSQL cursor that rows are read through. */
    private const CURSOR = 'tabstack_rows';

    private const MAX_DESCRIBED_COLUMNS = 60;

    /** SQLite pragmas that only report. */
    private const READ_PRAGMAS = [
        'TABLE_INFO', 'TABLE_XINFO', 'TABLE_LIST', 'INDEX_LIST', 'INDEX_INFO', 'INDEX_XINFO',
        'FOREIGN_KEY_LIST', 'FOREIGN_KEY_CHECK', 'DATABASE_LIST', 'COLLATION_LIST', 'FUNCTION_LIST',
        'MODULE_LIST', 'PRAGMA_LIST', 'COMPILE_OPTIONS', 'INTEGRITY_CHECK', 'QUICK_CHECK',
    ];

    public function __construct(
        private readonly DynamicConnectionService $connections,
        private readonly SqlStatementSplitter $splitter,
    ) {}

    /**
     * Run one or more statements against a saved connection, in order, and
     * time them. The run stops at the first statement that fails; the ones
     * before it have run and stay in the results.
     *
     * @param  array{confirmed?: bool, bindings?: array<array-key, mixed>, limit?: int, on_start?: Closure(?int): void}  $options  on_start is given the server's id for the session, which cancelling needs
     * @return array{results: list<QueryResult>, elapsed_ms: float, error: ?array{message: string, statement: int, line: int}, notice: ?string}
     *
     * @throws DestructiveQueryException when a destructive statement is not confirmed
     * @throws ReadOnlyConnectionException when a read-only connection is asked to write
     * @throws InvalidArgumentException when the script is rejected before anything runs
     */
    public function runScript(DatabaseConnection $connection, string $sql, array $options = []): array
    {
        $statements = $this->prepareScript($connection, $sql, $options['confirmed'] ?? false);
        $limit = $options['limit'] ?? self::DEFAULT_ROW_LIMIT;

        // Every value is checked before the first statement runs.
        $parameters = array_map(
            fn (array $statement) => $this->parametersFor($statement, $options['bindings'] ?? [], count($statements) > 1),
            $statements,
        );

        $database = $this->connections->connect($connection);
        $pdo = $database->getPdo();

        try {
            $this->connections->limitStatementTime($database, (int) config('tabstack.query_timeout'));
            $sessionId = $this->connections->sessionId($database);
        } catch (PDOException $e) {
            throw new InvalidArgumentException($this->sanitizedError($e));
        }

        if (isset($options['on_start'])) {
            $options['on_start']($sessionId);
        }

        $mysql = $connection->driver === 'mysql';
        $results = [];
        $error = null;
        $notice = null;
        $started = microtime(true);

        // Stream rows instead of loading a whole result set into memory.
        if ($mysql) {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        try {
            foreach ($statements as $index => $statement) {
                try {
                    $results[] = [
                        'sql' => $statement['sql'],
                        'line' => $statement['line'],
                        ...$this->execute($connection, $pdo, $statement, $parameters[$index], $limit, $sessionId),
                    ];
                } catch (PDOException $e) {
                    $error = ['message' => $this->sanitizedError($e), 'statement' => $index + 1, 'line' => $statement['line']];

                    break;
                }
            }

            // Each run has a connection of its own, so nothing could commit it later.
            if ($this->rollBackOpenTransaction($pdo, $connection->driver)) {
                $notice = 'A transaction was still open when the run ended, so it was rolled back. Put COMMIT in the same run.';
            }
        } catch (PDOException $e) {
            $error ??= ['message' => $this->sanitizedError($e), 'statement' => count($results), 'line' => 1];
        } finally {
            if ($mysql) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
        }

        return [
            'results' => $results,
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 2),
            'error' => $error,
            'notice' => $notice,
        ];
    }

    /**
     * The server's plan for one statement. Nothing is executed.
     *
     * @param  array<array-key, mixed>  $bindings
     * @return array{nodes: list<PlanNode>, columns: list<string>, rows: list<array<string, mixed>>, text: ?string}
     *
     * @throws InvalidArgumentException when the statement cannot be explained
     */
    public function explain(DatabaseConnection $connection, string $sql, array $bindings = []): array
    {
        $driver = $connection->driver;
        $statements = $this->splitter->split($sql, $driver);

        if (count($statements) !== 1) {
            throw new InvalidArgumentException($statements === [] ? 'No SQL statement to explain.' : 'Select a single statement to explain.');
        }

        $statement = [...$statements[0], 'code' => $this->maskLiteralsAndComments($statements[0]['sql'], $driver)];
        $first = $this->words($statement['code'])[0] ?? '';

        if ($first === 'EXPLAIN') {
            throw new InvalidArgumentException('This statement already starts with EXPLAIN. Run it instead.');
        }

        if ($driver === 'sqlite' && $this->attachesDatabase($statement['code'])) {
            throw new InvalidArgumentException('ATTACH is not allowed on SQLite connections.');
        }

        $parameters = $this->parametersFor($statement, $bindings, false);
        $database = $this->connections->connect($connection);

        // Without ANALYZE, EXPLAIN only plans: the statement itself never runs.
        $prefix = match ($driver) {
            'pgsql' => 'explain (format json) ',
            'sqlite' => 'explain query plan ',
            default => 'explain ',
        };

        try {
            $this->connections->limitStatementTime($database, (int) config('tabstack.query_timeout'));

            $prepared = $database->getPdo()->prepare($prefix.$statement['sql']);
            $this->bind($prepared, $parameters);
            $prepared->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = array_map(ResultValue::row(...), $prepared->fetchAll(PDO::FETCH_ASSOC));
            $prepared->closeCursor();
        } catch (PDOException $e) {
            throw new InvalidArgumentException($this->sanitizedError($e));
        }

        if ($driver === 'pgsql') {
            $plan = json_decode((string) (array_values($rows[0] ?? [])[0] ?? ''), true);
            $root = is_array($plan) ? ($plan[0]['Plan'] ?? null) : null;

            return [
                'nodes' => is_array($root) ? [$this->postgresNode($root)] : [],
                'columns' => [],
                'rows' => [],
                'text' => (string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        }

        return [
            'nodes' => $driver === 'sqlite' ? $this->sqliteNodes($rows) : array_map($this->mysqlNode(...), $rows),
            'columns' => array_map(strval(...), array_keys($rows[0] ?? [])),
            'rows' => $rows,
            'text' => null,
        ];
    }

    /**
     * The names of the :parameters a script expects, in order of appearance.
     *
     * @return list<string>
     */
    public function parameterNames(string $sql, string $driver): array
    {
        $names = [];

        foreach ($this->splitter->split($sql, $driver) as $statement) {
            $names = [...$names, ...$this->namesIn($this->maskLiteralsAndComments($statement['sql'], $driver))];
        }

        return array_values(array_unique($names));
    }

    /**
     * Split a script and check every statement of it. Nothing has run yet
     * when this throws.
     *
     * @return list<Statement>
     */
    private function prepareScript(DatabaseConnection $connection, string $sql, bool $confirmed): array
    {
        $driver = $connection->driver;
        $statements = [];

        foreach ($this->splitter->split($sql, $driver) as $statement) {
            $code = $this->maskLiteralsAndComments($statement['sql'], $driver);

            if (trim($code, " \t\r\n;") !== '') {
                $statements[] = [...$statement, 'code' => $code];
            }
        }

        if ($statements === []) {
            throw new InvalidArgumentException('No SQL statement to execute.');
        }

        if (count($statements) > self::MAX_STATEMENTS) {
            throw new InvalidArgumentException('A run holds at most '.self::MAX_STATEMENTS.' statements. Use Import for longer scripts.');
        }

        $reasons = [];

        foreach ($statements as $statement) {
            $code = $statement['code'];
            $where = count($statements) > 1 ? "Line {$statement['line']}: " : '';

            // SQLite would run the first statement and silently drop the rest.
            // MySQL bodies may hold ";" once DELIMITER has changed.
            if ($driver !== 'mysql' && ! $this->isTrigger($code) && $this->containsMultipleStatements($code)) {
                throw new InvalidArgumentException($where.'Could not tell where this statement ends.');
            }

            if ($driver === 'sqlite' && $this->attachesDatabase($code)) {
                throw new InvalidArgumentException($where.'ATTACH is not allowed on SQLite connections.');
            }

            if ($connection->read_only && ! $this->isReadStatement($code, $driver)) {
                throw new ReadOnlyConnectionException($where.'Only statements that read (SELECT, SHOW, EXPLAIN) run on a read-only connection.');
            }

            if (($reason = $this->destructiveReason($code)) !== null) {
                $reasons[] = $where.$reason;
            }
        }

        if ($reasons !== [] && ! $confirmed) {
            throw new DestructiveQueryException(count($reasons) === 1
                ? $reasons[0]
                : count($reasons).' statements change or remove data without a filter. '.$reasons[0]);
        }

        return $statements;
    }

    /**
     * @param  Statement  $statement
     * @param  array<string, int|string|null>  $parameters
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, row_count: int, truncated: bool, elapsed_ms: float}
     */
    private function execute(DatabaseConnection $connection, PDO $pdo, array $statement, array $parameters, int $limit, ?int $sessionId): array
    {
        $driver = $connection->driver;
        $started = microtime(true);
        $elapsed = fn (): float => round((microtime(true) - $started) * 1000, 2);

        // libpq loads a whole result set at once, so rows come through a
        // cursor. Inside a transaction of the script's own that is not safe:
        // a failed DECLARE would abort it.
        if ($driver === 'pgsql' && ! $pdo->inTransaction() && $this->isPlainQuery($statement['code'])) {
            $set = $this->readThroughCursor($pdo, $statement['sql'], $parameters, $limit);

            if ($set !== null) {
                return [...$set, 'elapsed_ms' => $elapsed()];
            }
        }

        $prepared = $pdo->prepare($statement['sql']);
        $this->bind($prepared, $parameters);
        $prepared->execute();

        if ($prepared->columnCount() === 0) {
            return ['columns' => [], 'rows' => [], 'row_count' => $prepared->rowCount(), 'truncated' => false, 'elapsed_ms' => $elapsed()];
        }

        $set = $this->read($prepared, $limit, $driver);
        $time = $elapsed();

        // MySQL would otherwise send every remaining row before the next statement.
        if ($set['truncated'] && $driver === 'mysql' && $sessionId !== null) {
            $this->connections->cancel($connection, $sessionId);
        }

        try {
            $prepared->closeCursor();

            if ($set['truncated'] && $driver === 'mysql') {
                // Takes the interruption if it arrived after the rows ended.
                $pdo->exec('do 0');
            }
        } catch (PDOException) {
            // The interrupted remainder of the result set.
        }

        return [...$set, 'elapsed_ms' => $time];
    }

    /**
     * Undo a transaction the script began and did not end.
     */
    private function rollBackOpenTransaction(PDO $pdo, string $driver): bool
    {
        if ($driver === 'sqlite') {
            // PDO does not notice a BEGIN that a statement sent to SQLite.
            try {
                $pdo->exec('rollback');

                return true;
            } catch (PDOException) {
                return false;
            }
        }

        if (! $pdo->inTransaction()) {
            return false;
        }

        $pdo->rollBack();

        return true;
    }

    /**
     * Read at most $limit rows of a PostgreSQL query through a cursor, in a
     * transaction of its own. Null when the statement cannot be a cursor's
     * query; nothing has run then.
     *
     * @param  array<string, int|string|null>  $parameters
     * @return ResultSet|null
     */
    private function readThroughCursor(PDO $pdo, string $sql, array $parameters, int $limit): ?array
    {
        $pdo->beginTransaction();

        try {
            // DECLARE plans the query without running it.
            $declare = $pdo->prepare('declare '.self::CURSOR.' no scroll cursor for '.$sql);
            $this->bind($declare, $parameters);
            $declare->execute();
        } catch (PDOException) {
            $pdo->rollBack();

            return null;
        }

        try {
            $fetch = $pdo->query('fetch forward '.($limit + 1).' from '.self::CURSOR);

            if ($fetch === false) {
                throw new PDOException('Could not read the rows.');
            }

            $set = $this->read($fetch, $limit, 'pgsql');
            $fetch->closeCursor();
            $pdo->exec('close '.self::CURSOR);
            $pdo->commit();

            return $set;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Read rows until the limit, noting whether more were left.
     *
     * @return ResultSet
     */
    private function read(PDOStatement $statement, int $limit, string $driver): array
    {
        $labels = null;
        $rows = [];
        $truncated = false;

        while (true) {
            // PostgreSQL looks every column's table up in the catalog to
            // describe it, so there the names come with the first row.
            $row = $labels === null && $driver === 'pgsql'
                ? $statement->fetch(PDO::FETCH_BOTH)
                : $statement->fetch(PDO::FETCH_NUM);

            if (! is_array($row)) {
                break;
            }

            if ($labels === null && $driver === 'pgsql') {
                $names = array_values(array_filter(array_keys($row), is_string(...)));
                $row = array_values(array_filter($row, is_int(...), ARRAY_FILTER_USE_KEY));
                // Two columns of one name share a key; then ask the driver.
                $labels = count($names) === count($row) ? $this->unique($names) : $this->describe($statement);
            }

            $labels ??= $this->describe($statement);

            if (count($rows) === $limit) {
                $truncated = true;

                break;
            }

            $rows[] = array_combine($labels, ResultValue::row($row));
        }

        // An empty PostgreSQL result has no row to take the names from. Asking
        // costs a query per column there, so very wide results go without.
        $labels ??= $driver !== 'pgsql' || $statement->columnCount() <= self::MAX_DESCRIBED_COLUMNS
            ? $this->describe($statement)
            : [];

        return ['columns' => $labels, 'rows' => $rows, 'row_count' => count($rows), 'truncated' => $truncated];
    }

    /**
     * Column names of a result set, in order.
     *
     * @return list<string>
     */
    private function describe(PDOStatement $statement): array
    {
        $names = [];

        for ($i = 0; $i < $statement->columnCount(); $i++) {
            $meta = $statement->getColumnMeta($i);
            $names[] = is_array($meta) && isset($meta['name']) ? (string) $meta['name'] : 'column_'.($i + 1);
        }

        return $this->unique($names);
    }

    /**
     * Rows are keyed by column, so a repeated name gets a number: id, id (2).
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function unique(array $names): array
    {
        $seen = [];

        return array_map(function (string $name) use (&$seen): string {
            $seen[$name] = ($seen[$name] ?? 0) + 1;

            return $seen[$name] === 1 ? $name : "{$name} ({$seen[$name]})";
        }, $names);
    }

    /**
     * @param  array<string, int|string|null>  $parameters
     */
    private function bind(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':'.$name, $value, match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            });
        }
    }

    /**
     * The values for the :parameters of one statement. Whole numbers are
     * bound as integers, so that they also work after LIMIT.
     *
     * @param  Statement  $statement
     * @param  array<array-key, mixed>  $bindings
     * @return array<string, int|string|null>
     */
    private function parametersFor(array $statement, array $bindings, bool $withLine): array
    {
        $parameters = [];

        foreach ($this->namesIn($statement['code']) as $name) {
            if (! array_key_exists($name, $bindings)) {
                throw new InvalidArgumentException(($withLine ? "Line {$statement['line']}: " : '')."No value was given for :{$name}.");
            }

            $value = $bindings[$name];

            $parameters[$name] = match (true) {
                $value === null => null,
                is_bool($value) => (int) $value,
                is_int($value) => $value,
                is_scalar($value) && preg_match('/^-?(0|[1-9]\d{0,17})$/', (string) $value) === 1 => (int) $value,
                is_scalar($value) => (string) $value,
                default => throw new InvalidArgumentException("The value of :{$name} must be text, a number or null."),
            };
        }

        return $parameters;
    }

    /**
     * :name placeholders in masked SQL. "::" is a PostgreSQL cast and ":=" an
     * assignment, not placeholders.
     *
     * @return list<string>
     */
    private function namesIn(string $code): array
    {
        preg_match_all('/(?<![:\w]):([A-Za-z_]\w*)/', $code, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Bare words of masked SQL, upper-cased, with "(" kept as a word.
     *
     * @return list<string>
     */
    private function words(string $code): array
    {
        preg_match_all('/\?[0-9a-f]*|[A-Za-z_][\w$]*|\(/', $code, $matches);

        return array_map(strtoupper(...), $matches[0]);
    }

    /** Whether masked SQL is a query whose rows a cursor can hand out. */
    private function isPlainQuery(string $code): bool
    {
        $words = $this->words($code);

        return in_array($words[0] ?? '', ['SELECT', 'VALUES', 'TABLE', 'WITH'], true)
            && array_intersect($words, ['INSERT', 'UPDATE', 'DELETE', 'MERGE', 'INTO']) === [];
    }

    /** Whether masked SQL defines a trigger, whose body holds statements. */
    private function isTrigger(string $code): bool
    {
        return preg_match('/^\s*CREATE\s+(TEMP\s+|TEMPORARY\s+)?TRIGGER\b/i', $code) === 1;
    }

    /**
     * Whether masked SQL only reads. Deliberately narrow: this guards a
     * read-only connection against mistakes, next to the server's own
     * read-only session.
     */
    private function isReadStatement(string $code, string $driver): bool
    {
        $words = $this->words($code);
        $first = $words[0] ?? '';

        if ($first === 'PRAGMA') {
            return $driver === 'sqlite' && in_array($words[1] ?? '', self::READ_PRAGMAS, true);
        }

        if (! in_array($first, ['SELECT', 'WITH', 'SHOW', 'EXPLAIN', 'DESCRIBE', 'DESC', 'VALUES', 'TABLE'], true)) {
            return false;
        }

        // EXPLAIN ANALYZE really executes the statement it explains.
        $writing = ['INSERT', 'UPDATE', 'DELETE', 'MERGE', 'INTO', 'CALL', ...($first === 'EXPLAIN' ? ['ANALYZE', 'ANALYSE'] : [])];

        foreach ($words as $i => $word) {
            // REPLACE the statement, not the replace() function.
            if (in_array($word, $writing, true) || ($word === 'REPLACE' && ($words[$i + 1] ?? '') !== '(')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return PlanNode
     */
    private function postgresNode(array $node): array
    {
        $label = (string) ($node['Node Type'] ?? 'Step');

        if (isset($node['Join Type']) && is_string($node['Join Type'])) {
            $label = "{$node['Join Type']} {$label}";
        }

        if (isset($node['Relation Name']) && is_string($node['Relation Name'])) {
            $label .= " on {$node['Relation Name']}";
        }

        if (isset($node['Index Name']) && is_string($node['Index Name'])) {
            $label .= " using {$node['Index Name']}";
        }

        $details = [];

        foreach (['Index Cond', 'Recheck Cond', 'Hash Cond', 'Merge Cond', 'Join Filter', 'Filter', 'Sort Key', 'Group Key'] as $key) {
            if (isset($node[$key])) {
                $details[] = $key.': '.(is_array($node[$key]) ? implode(', ', array_map(strval(...), $node[$key])) : (string) $node[$key]);
            }
        }

        $rows = isset($node['Plan Rows']) ? (float) $node['Plan Rows'] : null;

        return [
            'label' => $label,
            'detail' => $details === [] ? null : implode(' · ', $details),
            'rows' => $rows,
            'cost' => isset($node['Total Cost']) ? (float) $node['Total Cost'] : null,
            'warning' => ($node['Node Type'] ?? '') === 'Seq Scan' && $rows !== null && $rows >= 10000
                ? 'Reads the whole table'
                : null,
            'children' => array_map(
                fn (mixed $child) => $this->postgresNode(is_array($child) ? $child : []),
                array_values((array) ($node['Plans'] ?? [])),
            ),
        ];
    }

    /**
     * SQLite gives each step an id and the id of its parent.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<PlanNode>
     */
    private function sqliteNodes(array $rows, int $parent = 0): array
    {
        $nodes = [];

        foreach ($rows as $row) {
            if ((int) ($row['parent'] ?? 0) !== $parent) {
                continue;
            }

            $detail = (string) ($row['detail'] ?? '');

            $nodes[] = [
                'label' => $detail,
                'detail' => null,
                'rows' => null,
                'cost' => null,
                'warning' => preg_match('/^SCAN\b(?!.*\bUSING\b)/', $detail) === 1 ? 'Reads the whole table' : null,
                'children' => $this->sqliteNodes($rows, (int) ($row['id'] ?? 0)),
            ];
        }

        return $nodes;
    }

    /**
     * One row of MySQL's tabular EXPLAIN.
     *
     * @param  array<string, mixed>  $row
     * @return PlanNode
     */
    private function mysqlNode(array $row): array
    {
        $row = array_change_key_case($row);
        $text = fn (string $key): string => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
        $details = [];

        foreach (['type' => 'access', 'key' => 'index', 'ref' => 'ref', 'filtered' => 'filtered %', 'extra' => 'extra'] as $key => $name) {
            if ($text($key) !== '') {
                $details[] = "{$name}: {$text($key)}";
            }
        }

        return [
            'label' => trim($text('select_type').' '.$text('table')) ?: 'Step',
            'detail' => $details === [] ? null : implode(' · ', $details),
            'rows' => is_numeric($row['rows'] ?? null) ? (float) $row['rows'] : null,
            'cost' => null,
            'warning' => match (true) {
                strtoupper($text('type')) === 'ALL' => 'Reads the whole table',
                str_contains($text('extra'), 'Using filesort') => 'Sorts without an index',
                str_contains($text('extra'), 'Using temporary') => 'Builds a temporary table',
                default => null,
            },
            'children' => [],
        ];
    }

    /**
     * The same checks a run applies, for statements executed elsewhere.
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
