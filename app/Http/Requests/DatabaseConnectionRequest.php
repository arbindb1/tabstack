<?php

namespace App\Http\Requests;

use App\Exceptions\DatabaseConnectionException;
use App\Models\DatabaseConnection;
use App\Support\SqlitePathGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DatabaseConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'driver' => ['required', 'string', 'in:mysql,pgsql,sqlite'],
            'host' => ['required_unless:driver,sqlite', 'nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer'],
            'database' => [
                'bail', 'required', 'string', 'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->input('driver') !== 'sqlite') {
                        return;
                    }

                    try {
                        app(SqlitePathGuard::class)->resolve((string) $value);
                    } catch (DatabaseConnectionException $e) {
                        $fail($e->getMessage());
                    }
                },
            ],
            'username' => ['required_unless:driver,sqlite', 'nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'clear_password' => ['sometimes', 'boolean'],
            // Only for testing an edited connection with its saved password.
            'connection_id' => ['sometimes', 'nullable', 'integer'],
            'environment' => ['nullable', 'string', Rule::in(DatabaseConnection::ENVIRONMENTS)],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'read_only' => ['sometimes', 'boolean'],
            'ssl_mode' => [
                'nullable', 'string', Rule::in(DatabaseConnection::SSL_MODES),
                function (string $attribute, mixed $value, Closure $fail): void {
                    // PostgreSQL has no trusted store to fall back on here.
                    if ($this->input('driver') === 'pgsql' && $value !== 'require' && blank($this->input('ssl_ca'))) {
                        $fail('Verifying a PostgreSQL server needs its CA certificate.');
                    }
                },
            ],
            'ssl_ca' => [
                'nullable', 'string', 'max:65535',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (preg_match('/-----BEGIN CERTIFICATE-----.+-----END CERTIFICATE-----/s', (string) $value) !== 1
                        || @openssl_x509_read((string) $value) === false) {
                        $fail('The CA certificate must be in PEM format.');
                    }
                },
            ],
        ];
    }

    /**
     * The attributes to save. A SQLite file has no server, user or TLS.
     *
     * @return array<string, mixed>
     */
    public function connectionAttributes(): array
    {
        $data = $this->safe()->except(['clear_password', 'connection_id']);

        if ($data['driver'] === 'sqlite') {
            $data = [...$data, 'host' => null, 'port' => null, 'username' => null, 'password' => null, 'ssl_mode' => null, 'ssl_ca' => null];
        }

        return $data;
    }
}
