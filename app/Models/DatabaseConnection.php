<?php

namespace App\Models;

use Database\Factories\DatabaseConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $driver
 * @property string|null $host
 * @property string|null $port
 * @property string $database
 * @property string|null $username
 * @property string|null $password
 * @property string|null $environment
 * @property string|null $color
 * @property bool $read_only
 * @property string|null $ssl_mode
 * @property string|null $ssl_ca
 * @property string|null $active_schema
 *
 * @phpstan-type ConnectionAttributes array{driver: string, host: ?string, port: ?string, database: string, username: ?string, password: ?string, ssl_mode?: ?string, ssl_ca?: ?string, schema?: ?string, read_only?: bool}
 */
class DatabaseConnection extends Model
{
    /** @use HasFactory<DatabaseConnectionFactory> */
    use HasFactory;

    public const ENVIRONMENTS = ['local', 'development', 'testing', 'staging', 'production'];

    public const SSL_MODES = ['require', 'verify-ca', 'verify-full'];

    protected $fillable = [
        'user_id',
        'name',
        'driver',
        'host',
        'port',
        'database',
        'username',
        'password',
        'environment',
        'color',
        'read_only',
        'ssl_mode',
        'ssl_ca',
        'active_schema',
    ];

    protected $hidden = [
        'password',
        'ssl_ca',
    ];

    protected $attributes = [
        'read_only' => false,
    ];

    protected function casts(): array
    {
        return [
            'host' => 'encrypted',
            'port' => 'encrypted',
            'database' => 'encrypted',
            'username' => 'encrypted',
            'password' => 'encrypted',
            'read_only' => 'boolean',
            'ssl_ca' => 'encrypted',
            'active_schema' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Tab, $this>
     */
    public function tabs(): HasMany
    {
        return $this->hasMany(Tab::class)->orderBy('position');
    }

    /**
     * Tabs opened in the database or schema that is active now.
     *
     * @return HasMany<Tab, $this>
     */
    public function currentTabs(): HasMany
    {
        return $this->tabs()->where('schema_name', $this->active_schema);
    }

    /**
     * @return HasMany<QueryHistory, $this>
     */
    public function queryHistory(): HasMany
    {
        return $this->hasMany(QueryHistory::class);
    }

    /**
     * @return HasMany<Transfer, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(Transfer::class);
    }

    /**
     * Whether the workspace can switch between databases (MySQL) or schemas
     * (PostgreSQL) on this connection.
     */
    public function hasSchemas(): bool
    {
        return $this->driver !== 'sqlite';
    }

    /**
     * Connection attributes in the shape DynamicConnectionService expects.
     *
     * @return ConnectionAttributes
     */
    public function toConnectionConfig(): array
    {
        return [
            'driver' => $this->driver,
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => $this->username,
            'password' => $this->password,
            'ssl_mode' => $this->ssl_mode,
            'ssl_ca' => $this->ssl_ca,
            'schema' => $this->active_schema,
            'read_only' => $this->read_only,
        ];
    }
}
