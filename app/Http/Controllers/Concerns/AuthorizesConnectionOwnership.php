<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\ReadOnlyConnectionException;
use App\Models\DatabaseConnection;
use Illuminate\Http\Request;

trait AuthorizesConnectionOwnership
{
    protected function authorizeOwnership(Request $request, DatabaseConnection $connection): void
    {
        abort_unless($connection->user_id === $request->user()->id, 403);
    }

    /**
     * For requests that change the connected database.
     *
     * @throws ReadOnlyConnectionException
     */
    protected function authorizeWrite(Request $request, DatabaseConnection $connection): void
    {
        $this->authorizeOwnership($request, $connection);

        if ($connection->read_only) {
            throw new ReadOnlyConnectionException;
        }
    }
}
