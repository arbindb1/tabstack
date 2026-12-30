<?php

use App\Models\DatabaseConnection;
use App\Models\SavedQuery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->connection = DatabaseConnection::factory()->sqlite()->for($this->user)->create();
    $this->other = DatabaseConnection::factory()->sqlite()->for($this->user)->create();
    $this->actingAs($this->user);
});

function savedQueryPayload(array $overrides = []): array
{
    return [
        'name' => 'Recent customers',
        'note' => null,
        'sql_body' => 'select * from customers',
        'all_connections' => false,
        ...$overrides,
    ];
}

test('a query can be saved, edited and deleted', function () {
    $id = $this->postJson(route('connections.saved-queries.store', $this->connection), savedQueryPayload())
        ->assertCreated()
        ->assertJsonPath('query.database_connection_id', $this->connection->id)
        ->assertJsonPath('query.use_count', 0)
        ->json('query.id');

    $this->patchJson(
        route('connections.saved-queries.update', [$this->connection, $id]),
        savedQueryPayload(['name' => 'Renamed', 'note' => 'uat', 'all_connections' => true]),
    )->assertOk()
        ->assertJsonPath('query.name', 'Renamed')
        ->assertJsonPath('query.database_connection_id', null);

    $this->deleteJson(route('connections.saved-queries.destroy', [$this->connection, $id]))->assertOk();

    expect(SavedQuery::count())->toBe(0);
});

test('name and sql are required', function () {
    $this->postJson(
        route('connections.saved-queries.store', $this->connection),
        savedQueryPayload(['name' => '', 'sql_body' => '']),
    )->assertJsonValidationErrors(['name', 'sql_body']);
});

test('the list holds this connection and shared queries, most used first', function () {
    $mine = SavedQuery::factory()->for($this->user)->create(['database_connection_id' => $this->connection->id, 'name' => 'mine']);
    $shared = SavedQuery::factory()->for($this->user)->create(['database_connection_id' => null, 'name' => 'shared']);
    SavedQuery::factory()->for($this->user)->create(['database_connection_id' => $this->other->id]);
    SavedQuery::factory()->create(['database_connection_id' => null, 'user_id' => User::factory()]);

    $this->postJson(route('connections.saved-queries.use', [$this->connection, $shared]))
        ->assertOk()
        ->assertJsonPath('query.use_count', 1);

    $this->getJson(route('connections.saved-queries.index', $this->connection))
        ->assertOk()
        ->assertJsonCount(2, 'queries')
        ->assertJsonPath('queries.0.id', $shared->id)
        ->assertJsonPath('queries.1.id', $mine->id);
});

test('a query of another connection is not reachable through this one', function () {
    $query = SavedQuery::factory()->for($this->user)->create(['database_connection_id' => $this->other->id]);

    $this->deleteJson(route('connections.saved-queries.destroy', [$this->connection, $query]))->assertNotFound();
    $this->postJson(route('connections.saved-queries.use', [$this->connection, $query]))->assertNotFound();
});

test('another user cannot read or change saved queries', function () {
    $query = SavedQuery::factory()->for($this->user)->create(['database_connection_id' => null]);
    $intruder = User::factory()->create();
    $own = DatabaseConnection::factory()->sqlite()->for($intruder)->create();
    $this->actingAs($intruder);

    $this->getJson(route('connections.saved-queries.index', $this->connection))->assertForbidden();
    $this->patchJson(route('connections.saved-queries.update', [$own, $query]), savedQueryPayload())->assertNotFound();
    $this->deleteJson(route('connections.saved-queries.destroy', [$own, $query]))->assertNotFound();
});

test('a new sql tab can start with a saved query', function () {
    $this->postJson(route('connections.tabs.store', $this->connection), [
        'type' => 'sql', 'label' => 'Recent customers', 'sql_body' => 'select 1',
    ])->assertCreated()->assertJsonPath('tab.sql_body', 'select 1');
});
