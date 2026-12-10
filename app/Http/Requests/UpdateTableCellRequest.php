<?php

namespace App\Http\Requests;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTableCellRequest extends FormRequest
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
     * turns "" into null would otherwise change what gets written.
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
            'primary_key' => ['required', 'array'],
            'column' => ['required', 'string'],
            'value' => ['present', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value)) {
                    $fail('The value must be a string, number, boolean or null.');
                }
            }],
        ];
    }
}
