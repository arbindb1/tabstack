<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use App\Models\SavedQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SavedQueryController extends Controller
{
    use AuthorizesConnectionOwnership;

    /**
     * Queries saved for this connection, plus those shared by all connections.
     */
    public function index(Request $request, DatabaseConnection $connection): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $queries = SavedQuery::query()
            ->where('user_id', $request->user()->id)
            ->where(fn ($query) => $query
                ->where('database_connection_id', $connection->id)
                ->orWhereNull('database_connection_id'))
            ->orderByDesc('use_count')
            ->orderBy('name')
            ->get();

        return response()->json(['queries' => $queries]);
    }

    public function store(Request $request, DatabaseConnection $connection): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $query = SavedQuery::create([
            ...$this->validated($request, $connection),
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['query' => $query], 201);
    }

    public function update(Request $request, DatabaseConnection $connection, SavedQuery $savedQuery): JsonResponse
    {
        $this->authorizeSavedQuery($request, $connection, $savedQuery);

        $savedQuery->update($this->validated($request, $connection));

        return response()->json(['query' => $savedQuery]);
    }

    public function destroy(Request $request, DatabaseConnection $connection, SavedQuery $savedQuery): JsonResponse
    {
        $this->authorizeSavedQuery($request, $connection, $savedQuery);

        $savedQuery->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Count a reuse, so the most used queries are listed first.
     */
    public function use(Request $request, DatabaseConnection $connection, SavedQuery $savedQuery): JsonResponse
    {
        $this->authorizeSavedQuery($request, $connection, $savedQuery);

        $savedQuery->increment('use_count');

        return response()->json(['query' => $savedQuery]);
    }

    /**
     * @return array{name: string, note: ?string, sql_body: string, database_connection_id: ?int}
     */
    private function validated(Request $request, DatabaseConnection $connection): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'sql_body' => ['required', 'string', 'max:100000'],
            'all_connections' => ['required', 'boolean'],
        ]);

        return [
            'name' => $data['name'],
            'note' => $data['note'] ?? null,
            'sql_body' => $data['sql_body'],
            'database_connection_id' => $request->boolean('all_connections') ? null : $connection->id,
        ];
    }

    private function authorizeSavedQuery(Request $request, DatabaseConnection $connection, SavedQuery $savedQuery): void
    {
        $this->authorizeOwnership($request, $connection);

        abort_unless(
            $savedQuery->user_id === $request->user()->id
                && in_array($savedQuery->database_connection_id, [null, $connection->id], true),
            404,
        );
    }
}
