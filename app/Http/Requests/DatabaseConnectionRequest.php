<?php

namespace App\Http\Requests;

use App\Exceptions\DatabaseConnectionException;
use App\Support\SqlitePathGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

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
        ];
    }
}
