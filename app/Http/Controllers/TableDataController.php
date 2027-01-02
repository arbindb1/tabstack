<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Http\Requests\ApplyTableChangesRequest;
use App\Http\Requests\UpdateTableCellRequest;
use App\Models\DatabaseConnection;
use App\Services\TableDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class TableDataController extends Controller
{
    use AuthorizesConnectionOwnership;

    private const MAX_FILTERS = 20;

    /**
     * Return one page of rows for a table on the given connection, optionally
     * filtered and sorted.
     */
    public function rows(Request $request, DatabaseConnection $connection, string $table, TableDataService $service): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'sort' => ['sometimes', 'nullable', 'string', 'max:255'],
            'direction' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
            'match' => ['sometimes', 'nullable', Rule::in(['all', 'any'])],
            // JSON, so that the values arrive exactly as typed.
            'filters' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ]);

        $page = $data['page'] ?? 1;
        $perPage = $data['per_page'] ?? 50;
        $sort = isset($data['sort'])
            ? ['column' => $data['sort'], 'direction' => $data['direction'] ?? 'asc']
            : null;

        try {
            return response()->json($service->paginate(
                $connection,
                $table,
                $page,
                $perPage,
                $this->filters($data['filters'] ?? null),
                ($data['match'] ?? 'all') === 'any' ? 'any' : 'all',
                $sort,
            ));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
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

    /**
     * Commit edited, added and removed rows together, or preview the
     * statements that would run.
     */
    public function applyChanges(ApplyTableChangesRequest $request, DatabaseConnection $connection, string $table, TableDataService $service): JsonResponse
    {
        try {
            return response()->json($service->applyChanges($connection, $table, $request->changes(), $request->isDryRun()));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * @return list<array{column: string, operator: string, value?: mixed}>
     */
    private function filters(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true, 8, JSON_BIGINT_AS_STRING);
        $filters = [];

        foreach (is_array($decoded) ? $decoded : [null] as $filter) {
            if (! is_array($filter) || ! is_string($filter['column'] ?? null) || ! is_string($filter['operator'] ?? null)) {
                throw ValidationException::withMessages(['filters' => 'The filters are not valid.']);
            }

            $filters[] = ['column' => $filter['column'], 'operator' => $filter['operator'], 'value' => $filter['value'] ?? null];
        }

        if (count($filters) > self::MAX_FILTERS) {
            throw ValidationException::withMessages(['filters' => 'Use at most '.self::MAX_FILTERS.' filters.']);
        }

        return $filters;
    }
}
