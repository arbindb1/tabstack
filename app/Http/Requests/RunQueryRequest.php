<?php

namespace App\Http\Requests;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use App\Services\QueryExecutionService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RunQueryRequest extends FormRequest
{
    use AuthorizesConnectionOwnership;

    public function authorize(): bool
    {
        $connection = $this->route('connection');

        abort_unless($connection instanceof DatabaseConnection, 404);

        $this->authorizeOwnership($this, $connection);

        return true;
    }

    /**
     * Validate the body as sent: the global middleware that trims strings and
     * turns "" into null would otherwise change the parameter values.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $data = json_decode($this->getContent(), true, 512, JSON_BIGINT_AS_STRING);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sql' => ['required', 'string', 'max:2000000'],
            'confirmed' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', Rule::in(QueryExecutionService::ROW_LIMITS)],
            'query_id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'bindings' => ['sometimes', 'array', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $name => $item) {
                    if (preg_match('/^[A-Za-z_]\w*$/', (string) $name) !== 1 || is_array($item)) {
                        $fail('Parameters must be named values: text, numbers or null.');

                        return;
                    }
                }
            }],
        ];
    }

    public function sql(): string
    {
        return (string) $this->validationData()['sql'];
    }

    /**
     * The parameter values exactly as sent.
     *
     * @return array<array-key, mixed>
     */
    public function bindings(): array
    {
        return (array) ($this->validationData()['bindings'] ?? []);
    }
}
