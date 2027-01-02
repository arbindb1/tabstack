<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A change was attempted on a connection that is marked read-only.
 */
class ReadOnlyConnectionException extends RuntimeException
{
    public function __construct(string $message = 'This connection is read-only. Turn off read-only mode in its settings to make changes.')
    {
        parent::__construct($message);
    }

    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage(), 'message' => $this->getMessage()], 403);
    }
}
