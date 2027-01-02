<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\DatabaseConnectionController;
use App\Http\Controllers\SavedQueryController;
use App\Http\Controllers\SqlQueryController;
use App\Http\Controllers\TabController;
use App\Http\Controllers\TableDataController;
use App\Http\Controllers\TableStructureController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\TransferJobController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('connections/test', [DatabaseConnectionController::class, 'test'])->name('connections.test');
    Route::get('connections/{connection}/schema', [DatabaseConnectionController::class, 'schema'])->name('connections.schema');
    Route::put('connections/{connection}/schema', [DatabaseConnectionController::class, 'switchSchema'])->name('connections.schema.switch');
    Route::get('connections/{connection}/relations', [DatabaseConnectionController::class, 'relations'])->name('connections.relations');
    Route::get('connections/{connection}/definition', [DatabaseConnectionController::class, 'definition'])->name('connections.definition');

    Route::get('connections/{connection}/tabs', [TabController::class, 'index'])->name('connections.tabs.index');
    Route::post('connections/{connection}/tabs', [TabController::class, 'store'])->name('connections.tabs.store');
    Route::patch('connections/{connection}/tabs/{tab}', [TabController::class, 'update'])->name('connections.tabs.update');
    Route::delete('connections/{connection}/tabs/{tab}', [TabController::class, 'destroy'])->name('connections.tabs.destroy');

    Route::get('connections/{connection}/tables/{table}/rows', [TableDataController::class, 'rows'])->name('connections.tables.rows');
    Route::patch('connections/{connection}/tables/{table}/rows', [TableDataController::class, 'updateCell'])->name('connections.tables.rows.update');
    Route::post('connections/{connection}/tables/{table}/changes', [TableDataController::class, 'applyChanges'])->name('connections.tables.changes');
    Route::get('connections/{connection}/tables/{table}/structure', [TableStructureController::class, 'show'])->name('connections.tables.structure');
    Route::post('connections/{connection}/tables/{table}/truncate', [TableStructureController::class, 'truncate'])->name('connections.tables.truncate');
    Route::post('connections/{connection}/tables/{table}/rename', [TableStructureController::class, 'rename'])->name('connections.tables.rename');
    Route::delete('connections/{connection}/tables/{table}', [TableStructureController::class, 'destroy'])->name('connections.tables.destroy');

    Route::post('connections/{connection}/query', [SqlQueryController::class, 'run'])->name('connections.query');
    Route::post('connections/{connection}/query/cancel', [SqlQueryController::class, 'cancel'])->name('connections.query.cancel');
    Route::post('connections/{connection}/explain', [SqlQueryController::class, 'explain'])->name('connections.explain');
    Route::get('connections/{connection}/history', [SqlQueryController::class, 'history'])->name('connections.history.index');
    Route::delete('connections/{connection}/history', [SqlQueryController::class, 'clearHistory'])->name('connections.history.clear');
    Route::post('connections/{connection}/assistant', [AssistantController::class, 'ask'])->name('connections.assistant');

    Route::post('connections/{connection}/export/sql', [TransferController::class, 'exportSql'])->name('connections.export.sql');
    Route::post('connections/{connection}/export/csv', [TransferController::class, 'exportCsv'])->name('connections.export.csv');
    Route::post('connections/{connection}/import/csv/preview', [TransferController::class, 'previewCsv'])->name('connections.import.csv.preview');
    Route::post('connections/{connection}/import/csv', [TransferController::class, 'importCsv'])->name('connections.import.csv');
    Route::post('connections/{connection}/import/sql', [TransferController::class, 'importSql'])->name('connections.import.sql');

    Route::get('connections/{connection}/transfers', [TransferJobController::class, 'index'])->name('connections.transfers.index');
    Route::post('connections/{connection}/transfers', [TransferJobController::class, 'store'])->name('connections.transfers.store');
    Route::get('connections/{connection}/transfers/{transfer}', [TransferJobController::class, 'show'])->name('connections.transfers.show');
    Route::get('connections/{connection}/transfers/{transfer}/download', [TransferJobController::class, 'download'])->name('connections.transfers.download');
    Route::delete('connections/{connection}/transfers/{transfer}', [TransferJobController::class, 'destroy'])->name('connections.transfers.destroy');

    Route::get('connections/{connection}/saved-queries', [SavedQueryController::class, 'index'])->name('connections.saved-queries.index');
    Route::post('connections/{connection}/saved-queries', [SavedQueryController::class, 'store'])->name('connections.saved-queries.store');
    Route::patch('connections/{connection}/saved-queries/{savedQuery}', [SavedQueryController::class, 'update'])->name('connections.saved-queries.update');
    Route::delete('connections/{connection}/saved-queries/{savedQuery}', [SavedQueryController::class, 'destroy'])->name('connections.saved-queries.destroy');
    Route::post('connections/{connection}/saved-queries/{savedQuery}/use', [SavedQueryController::class, 'use'])->name('connections.saved-queries.use');

    Route::resource('connections', DatabaseConnectionController::class);
});
