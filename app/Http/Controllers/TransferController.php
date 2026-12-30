<?php

namespace App\Http\Controllers;

use App\Exceptions\DestructiveQueryException;
use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use App\Services\Transfer\CsvExportService;
use App\Services\Transfer\CsvImportService;
use App\Services\Transfer\SqlDumpService;
use App\Services\Transfer\SqlImportService;
use App\Support\UploadLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TransferController extends Controller
{
    use AuthorizesConnectionOwnership;

    public function exportSql(Request $request, DatabaseConnection $connection, SqlDumpService $dumper): BinaryFileResponse|JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'tables' => ['present', 'array'],
            'tables.*' => ['string'],
            'content' => ['required', Rule::in(['both', 'structure', 'data'])],
            'drop_if_exists' => ['required', 'boolean'],
            'if_not_exists' => ['required', 'boolean'],
            'insert_mode' => ['required', Rule::in(['insert', 'ignore'])],
            'batch_size' => ['required', 'integer', 'min:1', 'max:1000'],
            'transaction' => ['required', 'boolean'],
            'disable_foreign_keys' => ['required', 'boolean'],
            'gzip' => ['required', 'boolean'],
        ]);

        set_time_limit(0);

        try {
            $path = $dumper->dump($connection, array_values($data['tables']), [
                'content' => $data['content'],
                'drop_if_exists' => (bool) $data['drop_if_exists'],
                'if_not_exists' => (bool) $data['if_not_exists'],
                'insert_mode' => $data['insert_mode'],
                'batch_size' => (int) $data['batch_size'],
                'transaction' => (bool) $data['transaction'],
                'disable_foreign_keys' => (bool) $data['disable_foreign_keys'],
                'gzip' => (bool) $data['gzip'],
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $name = count($data['tables']) === 1 ? $data['tables'][0] : $connection->name;

        return $this->download($path, $name, $data['gzip'] ? 'sql.gz' : 'sql', $data['gzip'] ? 'application/gzip' : 'application/sql');
    }

    public function exportCsv(Request $request, DatabaseConnection $connection, CsvExportService $exporter): BinaryFileResponse|JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'table' => ['required', 'string'],
            'delimiter' => ['required', Rule::in(array_keys(CsvExportService::DELIMITERS))],
            'null_as' => ['required', Rule::in(array_keys(CsvExportService::NULL_VALUES))],
            'header' => ['required', 'boolean'],
            'bom' => ['required', 'boolean'],
            'crlf' => ['required', 'boolean'],
            'quote_all' => ['required', 'boolean'],
            'escape_formulas' => ['required', 'boolean'],
        ]);

        set_time_limit(0);

        try {
            $path = $exporter->export($connection, $data['table'], [
                'delimiter' => $data['delimiter'],
                'null_as' => $data['null_as'],
                'header' => (bool) $data['header'],
                'bom' => (bool) $data['bom'],
                'crlf' => (bool) $data['crlf'],
                'quote_all' => (bool) $data['quote_all'],
                'escape_formulas' => (bool) $data['escape_formulas'],
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return $this->download($path, $data['table'], 'csv', 'text/csv; charset=UTF-8');
    }

    public function previewCsv(Request $request, DatabaseConnection $connection, CsvImportService $importer): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'file' => $this->fileRules(),
            'delimiter' => ['nullable', Rule::in(array_keys(CsvExportService::DELIMITERS))],
            'header' => ['required', 'boolean'],
            'encoding' => ['required', Rule::in(['utf-8', 'windows-1252'])],
        ]);

        $this->raiseLimits();

        try {
            return response()->json($importer->preview(
                $this->contents($data['file']),
                $data['delimiter'] ?? null,
                (bool) $data['header'],
                $data['encoding'],
            ));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function importCsv(Request $request, DatabaseConnection $connection, CsvImportService $importer): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'file' => $this->fileRules(),
            'table' => ['required', 'string', 'max:128'],
            'create' => ['required', 'boolean'],
            'if_exists' => ['required', Rule::in(['fail', 'replace'])],
            'add_id' => ['required', 'boolean'],
            'columns' => ['required', 'array', 'max:500'],
            'columns.*.index' => ['required', 'integer', 'min:0'],
            'columns.*.name' => ['required', 'string', 'max:128'],
            'columns.*.type' => ['nullable', Rule::in(['text', 'integer', 'decimal'])],
            'delimiter' => ['required', Rule::in(array_keys(CsvExportService::DELIMITERS))],
            'header' => ['required', 'boolean'],
            'encoding' => ['required', Rule::in(['utf-8', 'windows-1252'])],
            'null_as' => ['required', Rule::in([...array_keys(CsvExportService::NULL_VALUES), 'never'])],
            'mode' => ['required', Rule::in(['insert', 'skip', 'update'])],
            'empty_table' => ['required', 'boolean'],
            'confirmed' => ['sometimes', 'boolean'],
        ]);

        $destroys = $request->boolean('create') ? $data['if_exists'] === 'replace' : $request->boolean('empty_table');

        if ($destroys && ! $request->boolean('confirmed')) {
            return response()->json([
                'requires_confirmation' => true,
                'reason' => $request->boolean('create')
                    ? "Table \"{$data['table']}\" is dropped if it exists, then recreated."
                    : "Every row in \"{$data['table']}\" is deleted before the import.",
            ], 409);
        }

        $this->raiseLimits();

        try {
            return response()->json($importer->import($connection, $this->contents($data['file']), [
                'table' => $data['table'],
                'create' => (bool) $data['create'],
                'if_exists' => $data['if_exists'],
                'add_id' => (bool) $data['add_id'],
                'columns' => array_values(array_map(fn (array $column) => [
                    'index' => (int) $column['index'],
                    'name' => (string) $column['name'],
                    'type' => $column['type'] ?? 'text',
                ], $data['columns'])),
                'delimiter' => $data['delimiter'],
                'header' => (bool) $data['header'],
                'encoding' => $data['encoding'],
                'null_as' => $data['null_as'],
                'mode' => $data['mode'],
                'empty_table' => (bool) $data['empty_table'],
            ]));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function importSql(Request $request, DatabaseConnection $connection, SqlImportService $importer): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'file' => $this->fileRules(),
            'mode' => ['required', Rule::in(['atomic', 'stop', 'continue'])],
            'confirmed' => ['sometimes', 'boolean'],
        ]);

        $this->raiseLimits();

        try {
            return response()->json($importer->import(
                $connection,
                $this->contents($data['file']),
                $data['mode'],
                $request->boolean('confirmed'),
            ));
        } catch (DestructiveQueryException $e) {
            return response()->json(['requires_confirmation' => true, 'reason' => $e->getMessage()], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * @return list<string>
     */
    private function fileRules(): array
    {
        return ['required', 'file', 'max:'.intdiv(UploadLimit::bytes(), 1024)];
    }

    private function raiseLimits(): void
    {
        set_time_limit(0);
        ini_set('memory_limit', '512M');
    }

    /** File contents, unpacking a gzipped upload. */
    private function contents(UploadedFile $file): string
    {
        $contents = (string) $file->get();

        if (! str_starts_with($contents, "\x1f\x8b")) {
            return $contents;
        }

        // The limit guards against small files that expand enormously.
        $limit = 4 * UploadLimit::bytes();
        $unpacked = @gzdecode($contents, $limit + 1);

        if ($unpacked === false || strlen($unpacked) > $limit) {
            throw new InvalidArgumentException('The compressed file is damaged or too large once unpacked.');
        }

        return $unpacked;
    }

    private function download(string $path, string $name, string $extension, string $type): BinaryFileResponse
    {
        $slug = Str::slug($name, '_') ?: 'export';

        return response()
            ->download($path, "{$slug}_".now()->format('Ymd_His').".{$extension}", ['Content-Type' => $type])
            ->deleteFileAfterSend();
    }
}
