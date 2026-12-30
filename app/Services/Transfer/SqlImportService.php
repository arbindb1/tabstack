<?php

namespace App\Services\Transfer;

use App\Exceptions\DestructiveQueryException;
use App\Models\DatabaseConnection;
use App\Services\QueryExecutionService;
use InvalidArgumentException;
use PDOException;

class SqlImportService
{
    private const MAX_REPORTED_ERRORS = 20;

    public function __construct(
        private readonly TransferConnection $transfer,
        private readonly SqlStatementSplitter $splitter,
        private readonly QueryExecutionService $queries,
    ) {}

    /**
     * Run a SQL script one statement at a time.
     *
     * @param  'atomic'|'stop'|'continue'  $mode  atomic runs one transaction and rolls back on the first error
     * @return array{executed: int, failed: int, rolled_back: bool, errors: list<array{line: int, message: string}>}
     *
     * @throws DestructiveQueryException when destructive statements are not confirmed
     */
    public function import(DatabaseConnection $connection, string $script, string $mode, bool $confirmed): array
    {
        $driver = $connection->driver;
        $statements = $this->splitter->split($script, $driver);

        if ($statements === []) {
            throw new InvalidArgumentException('The file has no SQL statements.');
        }

        $destructive = 0;

        foreach ($statements as $statement) {
            $check = $this->queries->inspect($statement['sql'], $driver);

            if ($check['forbidden'] !== null) {
                throw new InvalidArgumentException("Line {$statement['line']}: {$check['forbidden']}");
            }

            $destructive += $check['destructive'] === null ? 0 : 1;
        }

        if ($destructive > 0 && ! $confirmed) {
            throw new DestructiveQueryException(
                "{$destructive} of ".count($statements).' statements drop, alter or overwrite data. Back up the database first.',
            );
        }

        try {
            $pdo = $this->transfer->open($connection)->getPdo();
        } catch (PDOException $e) {
            throw $this->transfer->failure($e, $connection);
        }

        $atomic = $mode === 'atomic';
        $executed = 0;
        $failed = 0;
        $errors = [];
        $rolledBack = false;
        $after = [];

        if ($atomic) {
            // This setting is ignored inside a transaction, so apply it around it.
            $isKeySwitch = fn (array $statement) => $driver === 'sqlite' && preg_match('/^PRAGMA\s+foreign_keys\b/i', $statement['sql']) === 1;

            foreach (array_filter($statements, $isKeySwitch) as $statement) {
                preg_match('/OFF|0|false/i', $statement['sql']) ? $pdo->exec($statement['sql']) : $after[] = $statement['sql'];
                $executed++;
            }

            // The import's own transaction replaces the script's.
            $statements = array_values(array_filter($statements, fn (array $statement) => ! $isKeySwitch($statement)
                && preg_match('/^(BEGIN(\s+(TRANSACTION|WORK|DEFERRED|IMMEDIATE|EXCLUSIVE))?|START\s+TRANSACTION|COMMIT(\s+(TRANSACTION|WORK))?|END(\s+TRANSACTION)?|ROLLBACK)$/i', $statement['sql']) !== 1));

            $pdo->beginTransaction();
        }

        foreach ($statements as $statement) {
            try {
                $prepared = $pdo->prepare($statement['sql']);
                $prepared->execute();
                $prepared->closeCursor();
                $executed++;
            } catch (PDOException $e) {
                $failed++;

                if (count($errors) < self::MAX_REPORTED_ERRORS) {
                    $errors[] = ['line' => $statement['line'], 'message' => $this->transfer->errorText($e, $connection)];
                }

                if ($mode !== 'continue') {
                    break;
                }
            }
        }

        // MySQL ends the transaction by itself on CREATE, DROP and ALTER.
        if ($atomic && $pdo->inTransaction()) {
            if ($failed > 0) {
                $pdo->rollBack();
                $rolledBack = true;
            } else {
                $pdo->commit();
            }
        }

        foreach ($after as $sql) {
            $pdo->exec($sql);
        }

        return ['executed' => $executed, 'failed' => $failed, 'rolled_back' => $rolledBack, 'errors' => $errors];
    }
}
