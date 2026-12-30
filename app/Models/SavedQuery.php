<?php

namespace App\Models;

use Database\Factories\SavedQueryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $database_connection_id
 * @property string $name
 * @property string|null $note
 * @property string $sql_body
 * @property int $use_count
 */
class SavedQuery extends Model
{
    /** @use HasFactory<SavedQueryFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'database_connection_id',
        'name',
        'note',
        'sql_body',
    ];

    protected $attributes = [
        'use_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'database_connection_id' => 'integer',
            'use_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
