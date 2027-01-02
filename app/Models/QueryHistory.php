<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One run of the SQL editor.
 *
 * @property int $id
 * @property int $user_id
 * @property int $database_connection_id
 * @property string $sql_body
 * @property string $status
 * @property int $statement_count
 * @property int|null $row_count
 * @property float|null $elapsed_ms
 * @property string|null $error
 * @property Carbon|null $created_at
 */
class QueryHistory extends Model
{
    /** Runs kept for each connection; older ones are deleted. */
    public const KEEP = 200;

    /** Longer statements are stored cut off at this many bytes. */
    public const MAX_SQL_BYTES = 100_000;

    protected $fillable = [
        'user_id',
        'database_connection_id',
        'sql_body',
        'status',
        'statement_count',
        'row_count',
        'elapsed_ms',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'database_connection_id' => 'integer',
            'sql_body' => 'encrypted',
            'statement_count' => 'integer',
            'row_count' => 'integer',
            'elapsed_ms' => 'float',
        ];
    }

    /**
     * @return BelongsTo<DatabaseConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(DatabaseConnection::class, 'database_connection_id');
    }
}
