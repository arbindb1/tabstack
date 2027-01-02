<?php

namespace App\Http\Requests;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Models\DatabaseConnection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ApplyTableChangesRequest extends FormRequest
{
    use AuthorizesConnectionOwnership;

    public function authorize(): bool
    {
        $connection = $this->route('connection');

        abort_unless($connection instanceof DatabaseConnection, 404);

        // A preview writes nothing, so it is allowed on read-only connections.
        $this->isDryRun()
            ? $this->authorizeOwnership($this, $connection)
            : $this->authorizeWrite($this, $connection);

        return true;
    }

    public function isDryRun(): bool
    {
        return ($this->validationData()['dry_run'] ?? false) === true;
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
            'dry_run' => ['sometimes', 'boolean'],
            'updates' => ['sometimes', 'array'],
            'updates.*' => ['array:primary_key,values'],
            'updates.*.primary_key' => ['required', 'array'],
            'updates.*.values' => ['required', 'array'],
            'inserts' => ['sometimes', 'array'],
            'inserts.*' => ['array:values'],
            'inserts.*.values' => ['present', 'array'],
            'deletes' => ['sometimes', 'array'],
            'deletes.*' => ['array:primary_key'],
            'deletes.*.primary_key' => ['required', 'array'],
        ];
    }

    /**
     * The changes exactly as sent. validated() cannot be used: its wildcard
     * rules would rebuild rows whose column names contain dots.
     *
     * @return array{updates: list<mixed>, inserts: list<mixed>, deletes: list<mixed>}
     */
    public function changes(): array
    {
        $data = $this->validationData();

        return [
            'updates' => array_values((array) ($data['updates'] ?? [])),
            'inserts' => array_values((array) ($data['inserts'] ?? [])),
            'deletes' => array_values((array) ($data['deletes'] ?? [])),
        ];
    }
}
