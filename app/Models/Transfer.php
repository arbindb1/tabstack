<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * An export or import that runs outside the request that started it.
 *
 * @property int $id
 * @property int $user_id
 * @property int $database_connection_id
 * @property string $kind
 * @property string $format
 * @property string $status
 * @property int $progress
 * @property string|null $message
 * @property array<string, mixed> $options
 * @property string|null $source_path
 * @property string|null $result_path
 * @property string|null $result_name
 * @property array<string, mixed>|null $result
 * @property string|null $error
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class Transfer extends Model
{
    /** Finished transfers and their files are deleted after this many hours. */
    public const KEEP_HOURS = 24;

    public const DISK = 'local';

    protected $fillable = [
        'user_id',
        'database_connection_id',
        'kind',
        'format',
        'status',
        'progress',
        'message',
        'options',
        'source_path',
        'result_path',
        'result_name',
        'result',
        'error',
        'finished_at',
    ];

    protected $hidden = [
        'options',
        'source_path',
        'result_path',
    ];

    protected $attributes = [
        'status' => 'queued',
        'progress' => 0,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'database_connection_id' => 'integer',
            'progress' => 'integer',
            'options' => 'array',
            'result' => 'array',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Transfer $transfer): void {
            Storage::disk(self::DISK)->delete(array_filter([$transfer->source_path, $transfer->result_path]));
        });
    }

    /**
     * @return BelongsTo<DatabaseConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(DatabaseConnection::class, 'database_connection_id');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['done', 'failed'], true);
    }
}
