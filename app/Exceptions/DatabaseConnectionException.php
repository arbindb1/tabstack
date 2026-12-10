<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A connection failure whose message is safe to show to the client.
 */
class DatabaseConnectionException extends RuntimeException
{
    /**
     * Already logged (redacted) where it is thrown, so skip default reporting.
     */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage(), 'message' => $this->getMessage()], 422);
    }
}
