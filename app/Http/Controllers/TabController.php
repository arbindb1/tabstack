<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use App\Models\Tab;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TabController extends Controller
{
    use AuthorizesConnectionOwnership;

    /**
     * List the open tabs for a connection, in display order. Each database or
     * schema of the connection has its own set.
     */
    public function index(Request $request, DatabaseConnection $connection): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        return response()->json(['tabs' => $connection->currentTabs()->get()]);
    }

    /**
     * Open a new tab (table data view, SQL editor or diagram) for a connection.
     */
    public function store(Request $request, DatabaseConnection $connection): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'type' => ['required', Rule::in(Tab::TYPES)],
            'label' => ['required', 'string', 'max:255'],
            'table_name' => ['required_if:type,table', 'nullable', 'string', 'max:255'],
            'sql_body' => ['sometimes', 'nullable', 'string'],
            // JSON, so that filter values arrive exactly as typed.
            'state' => ['sometimes', 'nullable', 'json', 'max:20000'],
        ]);

        $tab = $connection->tabs()->create([
            'type' => $data['type'],
            'label' => $data['label'],
            'table_name' => $data['table_name'] ?? null,
            'sql_body' => $data['type'] === 'sql' ? ($data['sql_body'] ?? '') : null,
            'schema_name' => $connection->active_schema,
            'state' => $this->state($data['state'] ?? null),
            'position' => (int) $connection->tabs()->max('position') + 1,
            'is_active' => true,
        ]);

        $connection->currentTabs()->whereKeyNot($tab->id)->update(['is_active' => false]);

        return response()->json(['tab' => $tab], 201);
    }

    /**
     * Rename a tab, edit its SQL body or view state, reorder it, or mark it active.
     */
    public function update(Request $request, DatabaseConnection $connection, Tab $tab): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);
        $this->authorizeTab($connection, $tab);

        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:255'],
            'sql_body' => ['sometimes', 'nullable', 'string'],
            'state' => ['sometimes', 'nullable', 'json', 'max:20000'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('state', $data)) {
            $data['state'] = $this->state($data['state']);
        }

        $tab->update($data);

        if ($request->boolean('is_active')) {
            $connection->tabs()
                ->where('schema_name', $tab->schema_name)
                ->whereKeyNot($tab->id)
                ->update(['is_active' => false]);
        }

        return response()->json(['tab' => $tab->fresh()]);
    }

    /**
     * Close a tab.
     */
    public function destroy(Request $request, DatabaseConnection $connection, Tab $tab): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);
        $this->authorizeTab($connection, $tab);

        $tab->delete();

        return response()->json(['success' => true]);
    }

    protected function authorizeTab(DatabaseConnection $connection, Tab $tab): void
    {
        abort_unless($tab->database_connection_id === $connection->id, 404);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function state(?string $json): ?array
    {
        $state = $json === null ? null : json_decode($json, true, 16, JSON_BIGINT_AS_STRING);

        return is_array($state) ? $state : null;
    }
}
