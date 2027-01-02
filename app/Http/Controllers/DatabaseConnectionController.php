<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesConnectionOwnership;
use App\Http\Requests\DatabaseConnectionRequest;
use App\Models\DatabaseConnection;
use App\Services\DynamicConnectionService;
use App\Services\QueryExecutionService;
use App\Services\SchemaIntrospectionService;
use App\Support\UploadLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DatabaseConnectionController extends Controller
{
    use AuthorizesConnectionOwnership;

    /**
     * List the authenticated user's saved connections.
     */
    public function index(Request $request): Response
    {
        return Inertia::render('connections/index', [
            'connections' => $request->user()
                ->databaseConnections()
                ->orderBy('name')
                ->get(['id', 'name', 'driver', 'host', 'database', 'environment', 'color', 'read_only', 'created_at']),
        ]);
    }

    /**
     * Show the form for creating a new connection.
     */
    public function create(): Response
    {
        return Inertia::render('connections/create');
    }

    /**
     * Save a new connection for the authenticated user.
     */
    public function store(DatabaseConnectionRequest $request): RedirectResponse
    {
        $request->user()->databaseConnections()->create($request->connectionAttributes());

        return to_route('connections.index');
    }

    /**
     * Show the workspace (schema explorer) for a connection.
     */
    public function show(Request $request, DatabaseConnection $connection): Response
    {
        $this->authorizeOwnership($request, $connection);

        return Inertia::render('connections/show', [
            'connection' => [
                ...$connection->only(['id', 'name', 'driver', 'database', 'environment', 'color', 'read_only']),
                'schema' => $connection->active_schema,
            ],
            'maxUploadBytes' => UploadLimit::bytes(),
            'features' => [
                'assistant' => filled(config('services.anthropic.key')),
                'row_limits' => QueryExecutionService::ROW_LIMITS,
            ],
        ]);
    }

    /**
     * Show the form for editing a connection.
     */
    public function edit(Request $request, DatabaseConnection $connection): Response
    {
        $this->authorizeOwnership($request, $connection);

        return Inertia::render('connections/edit', [
            'connection' => [
                ...$connection->only([
                    'id', 'name', 'driver', 'host', 'port', 'database', 'username',
                    'environment', 'color', 'read_only', 'ssl_mode', 'ssl_ca',
                ]),
                // The password itself never goes back to the browser.
                'has_password' => $connection->password !== null,
            ],
        ]);
    }

    /**
     * Update an existing connection.
     */
    public function update(DatabaseConnectionRequest $request, DatabaseConnection $connection): RedirectResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->connectionAttributes();
        $moved = $this->serverChanged($connection, $data);

        if (($data['password'] ?? null) === null && ! $request->boolean('clear_password') && $data['driver'] !== 'sqlite') {
            // A blank password keeps the saved one, but only for the server
            // and user it was saved for: it must not be sent anywhere else.
            if ($moved && $connection->password !== null) {
                throw ValidationException::withMessages([
                    'password' => 'Enter the password again: the server or user changed.',
                ]);
            }

            unset($data['password']);
        }

        // The chosen database or schema belongs to the old server.
        if ($moved || (array_key_exists('database', $data) && $data['database'] !== $connection->database)) {
            $data['active_schema'] = null;
        }

        $connection->update($data);

        return to_route('connections.index');
    }

    /**
     * Delete a connection.
     */
    public function destroy(Request $request, DatabaseConnection $connection): RedirectResponse
    {
        $this->authorizeOwnership($request, $connection);

        $connection->delete();

        return to_route('connections.index');
    }

    /**
     * Attempt a live connection with the given (not necessarily saved) credentials.
     */
    public function test(DatabaseConnectionRequest $request, DynamicConnectionService $service): JsonResponse
    {
        $data = $request->connectionAttributes();
        $password = $data['password'] ?? null;

        // The edit form leaves the password blank to keep the saved one.
        if ($password === null && $request->filled('connection_id')) {
            $saved = $request->user()->databaseConnections()->find($request->integer('connection_id'));

            if ($saved !== null && ! $this->serverChanged($saved, $data)) {
                $password = $saved->password;
            }
        }

        $success = $service->testConnection([
            'driver' => $request->string('driver')->toString(),
            'host' => $data['host'] ?? null,
            'port' => isset($data['port']) ? (string) $data['port'] : null,
            'database' => $request->string('database')->toString(),
            'username' => $data['username'] ?? null,
            'password' => $password,
            'ssl_mode' => $data['ssl_mode'] ?? null,
            'ssl_ca' => $data['ssl_ca'] ?? null,
        ], $error);

        return response()->json(['success' => $success, 'message' => $error]);
    }

    /**
     * Return what the explorer lists for a connection as JSON: tables, views
     * and routines of the current schema, and the schemas to switch to.
     */
    public function schema(Request $request, DatabaseConnection $connection, SchemaIntrospectionService $service): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        return response()->json($service->overview($connection));
    }

    /**
     * Point the workspace at another database (MySQL) or schema (PostgreSQL).
     */
    public function switchSchema(Request $request, DatabaseConnection $connection, DynamicConnectionService $connections, SchemaIntrospectionService $service): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate(['schema' => ['required', 'string', 'max:255']]);

        if (! $connection->hasSchemas()) {
            return response()->json(['error' => 'A SQLite connection has a single database.'], 422);
        }

        // Looked at from the default schema, to learn which one that is.
        $connection->active_schema = null;
        $database = $connections->connect($connection);

        if (! in_array($data['schema'], $service->schemas($database), true)) {
            return response()->json(['error' => 'Unknown database or schema.'], 422);
        }

        $default = $connection->driver === 'mysql'
            ? $connection->database
            : (string) $database->scalar('select current_schema()');

        $connection->active_schema = $data['schema'] === $default ? null : $data['schema'];
        $connection->save();

        return response()->json(['schema' => $connection->active_schema]);
    }

    /**
     * Primary and foreign keys of every table, for the diagram.
     */
    public function relations(Request $request, DatabaseConnection $connection, SchemaIntrospectionService $service): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        return response()->json(['tables' => $service->relations($connection)]);
    }

    /**
     * The statement that creates a view or a routine.
     */
    public function definition(Request $request, DatabaseConnection $connection, SchemaIntrospectionService $service): JsonResponse
    {
        $this->authorizeOwnership($request, $connection);

        $data = $request->validate([
            'kind' => ['required', Rule::in(['view', 'function', 'procedure'])],
            'name' => ['required', 'string', 'max:255'],
        ]);

        return response()->json(['definition' => $service->definition($connection, $data['kind'], $data['name'])]);
    }

    /**
     * Whether an update points the connection at another server or user.
     *
     * @param  array<string, mixed>  $data
     */
    private function serverChanged(DatabaseConnection $connection, array $data): bool
    {
        foreach (['driver', 'host', 'port', 'username'] as $field) {
            if (array_key_exists($field, $data) && (string) ($data[$field] ?? '') !== (string) ($connection->{$field} ?? '')) {
                return true;
            }
        }

        return false;
    }
}
