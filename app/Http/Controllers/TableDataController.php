<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Http\Requests\UpdateTableCellRequest;
use App\Models\DatabaseConnection;
use App\Services\TableDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TableDataController extends Controller
{
    use AuthorizesConnectionOwnership;

    /**
     * Return one page of rows for a table on the given connection.
     */
    public function rows(Request $request, DatabaseConnection $connection, string $table, TableDataService $service): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $page = $data['page'] ?? 1;
        $perPage = $data['per_page'] ?? 50;

        return response()->json($service->paginate($connection, $table, $page, $perPage));
    }

    /**
     * Update a single cell of a row, addressed by its primary key. Ownership
     * is checked by the form request, ahead of validation.
     */
    public function updateCell(UpdateTableCellRequest $request, DatabaseConnection $connection, string $table, TableDataService $service): JsonResponse
    {
        $data = $request->validated();

        try {
            return response()->json($service->updateCell($connection, $table, $data['primary_key'], $data['column'], $data['value']));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
