<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use App\Services\SchemaIntrospectionService;
use App\Services\TableOperationsService;
use App\Services\Transfer\SqlDumpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TableStructureController extends Controller
{
    use AuthorizesConnectionOwnership;

    /**
     * Columns, indexes, foreign keys and the CREATE statement of a table or view.
     */
    public function show(Request $request, DatabaseConnection $connection, string $table, SchemaIntrospectionService $schema, SqlDumpService $dumper): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $structure = $schema->structure($connection, $table);

        return response()->json([
            ...$structure,
            'ddl' => $structure['kind'] === 'view'
                ? $schema->definition($connection, 'view', $table).';'
                : $dumper->createStatement($connection, $table),
        ]);
    }

    /**
     * Delete every row of a table.
     */
    public function truncate(Request $request, DatabaseConnection $connection, string $table, TableOperationsService $operations): JsonResponse
    {
        $this->authorizeWrite($request, $connection);

        if (! $request->boolean('confirmed')) {
            return $this->confirmation("Every row in \"{$table}\" is deleted. This cannot be undone.");
        }

        try {
            $operations->truncate($connection, $table);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true]);
    }

    public function rename(Request $request, DatabaseConnection $connection, string $table, TableOperationsService $operations): JsonResponse
    {
        $this->authorizeWrite($request, $connection);

        $data = $request->validate(['name' => ['required', 'string', 'max:63']]);

        try {
            $operations->rename($connection, $table, $data['name']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // Tabs follow the table to its new name.
        $connection->currentTabs()
            ->where('type', 'table')
            ->where('table_name', $table)
            ->update(['table_name' => $data['name'], 'label' => $data['name']]);

        return response()->json(['success' => true, 'name' => $data['name']]);
    }

    /**
     * Drop a table or a view.
     */
    public function destroy(Request $request, DatabaseConnection $connection, string $table, TableOperationsService $operations): JsonResponse
    {
        $this->authorizeWrite($request, $connection);

        if (! $request->boolean('confirmed')) {
            return $this->confirmation("\"{$table}\" and everything in it is dropped. This cannot be undone.");
        }

        try {
            $operations->drop($connection, $table);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $connection->currentTabs()->where('type', 'table')->where('table_name', $table)->delete();

        return response()->json(['success' => true]);
    }

    private function confirmation(string $reason): JsonResponse
    {
        return response()->json(['requires_confirmation' => true, 'reason' => $reason], 409);
    }
}
