<?php

use App\Models\DatabaseConnection;
use App\Models\Tab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->path = tempSqliteDatabase('create table widgets (id integer primary key)');
    $this->user = User::factory()->create();
    $this->connection = DatabaseConnection::factory()->sqlite()->for($this->user)->create(['database' => $this->path]);
});

afterEach(function () {
    @unlink($this->path);
});

test('tabs can be opened and listed in position order', function () {
    $this->actingAs($this->user);

    $this->postJson(route('connections.tabs.store', $this->connection), [
        'type' => 'table', 'label' => 'widgets', 'table_name' => 'widgets',
    ])->assertCreated()->assertJsonPath('tab.position', 1);

    $this->postJson(route('connections.tabs.store', $this->connection), [
        'type' => 'sql', 'label' => 'Query',
    ])->assertCreated()->assertJsonPath('tab.position', 2);

    $this->getJson(route('connections.tabs.index', $this->connection))
        ->assertOk()
        ->assertJsonPath('tabs.0.label', 'widgets')
        ->assertJsonPath('tabs.1.label', 'Query');
});

test('a table tab requires a table name', function () {
    $this->actingAs($this->user)
        ->postJson(route('connections.tabs.store', $this->connection), ['type' => 'table', 'label' => 'x'])
        ->assertJsonValidationErrors('table_name');
});

test('tabs can be renamed, edited, reordered and closed', function () {
    $first = Tab::factory()->sql()->for($this->connection, 'connection')->create(['position' => 1]);
    $second = Tab::factory()->sql()->for($this->connection, 'connection')->create(['position' => 2]);
    $this->actingAs($this->user);

    $this->patchJson(route('connections.tabs.update', [$this->connection, $first]), [
        'label' => 'Renamed', 'sql_body' => 'select 1', 'position' => 3,
    ])->assertOk()->assertJsonPath('tab.label', 'Renamed')->assertJsonPath('tab.sql_body', 'select 1');

    $this->getJson(route('connections.tabs.index', $this->connection))
        ->assertJsonPath('tabs.0.id', $second->id)
        ->assertJsonPath('tabs.1.id', $first->id);

    $this->deleteJson(route('connections.tabs.destroy', [$this->connection, $first]))->assertOk();

    expect(Tab::find($first->id))->toBeNull();
});

test('activating a tab deactivates the others', function () {
    $first = Tab::factory()->for($this->connection, 'connection')->create(['is_active' => true]);
    $second = Tab::factory()->for($this->connection, 'connection')->create();

    $this->actingAs($this->user)
        ->patchJson(route('connections.tabs.update', [$this->connection, $second]), ['is_active' => true])
        ->assertOk();

    expect($first->refresh()->is_active)->toBeFalse()
        ->and($second->refresh()->is_active)->toBeTrue();
});

test('other users cannot access tabs', function () {
    $tab = Tab::factory()->for($this->connection, 'connection')->create();
    $this->actingAs(User::factory()->create());

    $this->getJson(route('connections.tabs.index', $this->connection))->assertForbidden();
    $this->postJson(route('connections.tabs.store', $this->connection), ['type' => 'sql', 'label' => 'x'])->assertForbidden();
    $this->patchJson(route('connections.tabs.update', [$this->connection, $tab]), ['label' => 'x'])->assertForbidden();
    $this->deleteJson(route('connections.tabs.destroy', [$this->connection, $tab]))->assertForbidden();
});

test('a tab from another connection is not found', function () {
    $tab = Tab::factory()->create();

    $this->actingAs($this->user)
        ->patchJson(route('connections.tabs.update', [$this->connection, $tab]), ['label' => 'x'])
        ->assertNotFound();
});
