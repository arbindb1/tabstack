<?php

namespace App\Http\Controllers;

use App\Exceptions\DatabaseConnectionException;
use App\Exceptions\DestructiveQueryException;
use App\Exceptions\ReadOnlyConnectionException;
use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Http\Requests\RunQueryRequest;
use App\Models\DatabaseConnection;
use App\Models\QueryHistory;
use App\Services\DynamicConnectionService;
use App\Services\QueryExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

class SqlQueryController extends Controller
{
    use AuthorizesConnectionOwnership;

    /**
     * Run the statements of a script against the connection and return a
     * result grid and the execution time for each.
     */
    public function run(RunQueryRequest $request, DatabaseConnection $connection, QueryExecutionService $service): JsonResponse
    {
        $data = $request->validated();
        $sql = $request->sql();
        $cancelKey = $this->cancelKey($request, $connection, $data['query_id'] ?? null);

        // The server's own limit should end a slow statement first.
        $timeout = (int) config('tabstack.query_timeout');
        set_time_limit($timeout > 0 ? $timeout + 30 : 0);

        try {
            $outcome = $service->runScript($connection, $sql, [
                'confirmed' => (bool) ($data['confirmed'] ?? false),
                'bindings' => $request->bindings(),
                'limit' => (int) ($data['limit'] ?? QueryExecutionService::DEFAULT_ROW_LIMIT),
                'on_start' => function (?int $sessionId) use ($cancelKey): void {
                    if ($cancelKey !== null && $sessionId !== null) {
                        Cache::put($cancelKey, $sessionId, now()->addHour());
                    }
                },
            ]);
        } catch (DestructiveQueryException $e) {
            return response()->json(['requires_confirmation' => true, 'reason' => $e->getMessage()], 409);
        } catch (ReadOnlyConnectionException $e) {
            throw $e;
        } catch (DatabaseConnectionException|InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'Query execution failed'], 422);
        } finally {
            if ($cancelKey !== null) {
                Cache::forget($cancelKey);
            }
        }

        $this->remember($request, $connection, $sql, $outcome);

        if ($outcome['error'] !== null) {
            return response()->json([
                'error' => $outcome['error']['message'],
                'failed_statement' => $outcome['error']['statement'],
                'line' => $outcome['error']['line'],
                'results' => $outcome['results'],
                'elapsed_ms' => $outcome['elapsed_ms'],
                'notice' => $outcome['notice'],
            ], 422);
        }

        return response()->json([
            'results' => $outcome['results'],
            'elapsed_ms' => $outcome['elapsed_ms'],
            'notice' => $outcome['notice'],
        ]);
    }

    /**
     * Interrupt a run of this user that is still going.
     */
    public function cancel(Request $request, DatabaseConnection $connection, DynamicConnectionService $connections): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate(['query_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/']]);
        $sessionId = Cache::pull((string) $this->cancelKey($request, $connection, $data['query_id']));

        return response()->json([
            'cancelled' => is_int($sessionId) && $connections->cancel($connection, $sessionId),
        ]);
    }

    /**
     * The server's plan for one statement.
     */
    public function explain(RunQueryRequest $request, DatabaseConnection $connection, QueryExecutionService $service): JsonResponse
    {
        try {
            return response()->json($service->explain($connection, $request->sql(), $request->bindings()));
        } catch (DatabaseConnectionException|InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * The most recent runs on this connection, newest first.
     */
    public function history(Request $request, DatabaseConnection $connection): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        return response()->json([
            'history' => $connection->queryHistory()->latest('id')->limit(QueryHistory::KEEP)->get(),
        ]);
    }

    public function clearHistory(Request $request, DatabaseConnection $connection): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $connection->queryHistory()->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Keep the run in the connection's history. A failure here must not hide
     * the results of a run that has already happened.
     *
     * @param  array{results: list<array{row_count: int, columns: list<string>}>, elapsed_ms: float, error: ?array{message: string, statement: int, line: int}, notice: ?string}  $outcome
     */
    private function remember(Request $request, DatabaseConnection $connection, string $sql, array $outcome): void
    {
        try {
            $last = $outcome['results'] === [] ? null : $outcome['results'][array_key_last($outcome['results'])];

            $connection->queryHistory()->create([
                'user_id' => $request->user()->id,
                'sql_body' => mb_strcut(trim($sql), 0, QueryHistory::MAX_SQL_BYTES),
                'status' => $outcome['error'] === null ? 'ok' : 'error',
                'statement_count' => count($outcome['results']) + ($outcome['error'] === null ? 0 : 1),
                'row_count' => $last['row_count'] ?? null,
                'elapsed_ms' => $outcome['elapsed_ms'],
                'error' => $outcome['error']['message'] ?? null,
            ]);

            $oldest = $connection->queryHistory()->latest('id')->skip(QueryHistory::KEEP)->value('id');

            if ($oldest !== null) {
                $connection->queryHistory()->where('id', '<=', $oldest)->delete();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function cancelKey(Request $request, DatabaseConnection $connection, ?string $queryId): ?string
    {
        return $queryId === null
            ? null
            : "tabstack:query:{$request->user()->id}:{$connection->id}:{$queryId}";
    }
}
