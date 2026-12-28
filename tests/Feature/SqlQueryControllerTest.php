<?php

use App\Models\DatabaseConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->path = tempSqliteDatabase(
        'create table items (id integer primary key, name text)',
        "insert into items values (1, 'a'), (2, 'b')",
    );
    $this->user = User::factory()->create();
    $this->connection = DatabaseConnection::factory()->sqlite()->for($this->user)->create(['database' => $this->path]);
    $this->query = fn (string $sql, array $extra = []) => $this->actingAs($this->user)
        ->postJson(route('connections.query', $this->connection), ['sql' => $sql, ...$extra]);
    $this->itemCount = fn () => (int) (new PDO('sqlite:'.$this->path))->query('select count(*) from items')->fetchColumn();
});

afterEach(function () {
    @unlink($this->path);
});

test('select returns rows and elapsed time', function () {
    ($this->query)('select * from items order by id')
        ->assertOk()
        ->assertJsonPath('row_count', 2)
        ->assertJsonPath('columns', ['id', 'name'])
        ->assertJsonStructure(['elapsed_ms']);
});

test('multiple statements are rejected', function (string $sql) {
    ($this->query)($sql)->assertStatus(422)->assertJsonPath('error', 'Only a single SQL statement may be executed at a time.');

    expect(($this->itemCount)())->toBe(2);
})->with([
    'select 1; delete from items',
    "-- it's\nselect 1; delete from items",
]);

test('semicolons in comments and strings are not separators', function () {
    ($this->query)("select ';' as a -- ; trailing")->assertOk();
});

test('destructive statements require confirmation', function (string $sql) {
    ($this->query)($sql)
        ->assertStatus(409)
        ->assertJsonPath('requires_confirmation', true)
        ->assertJsonStructure(['reason']);

    expect(($this->itemCount)())->toBe(2);
})->with([
    'drop table items',
    'alter table items add column x text',
    'truncate table items',
    'delete from items',
    "/* note */ -- note\n DELETE FROM items",
    'delete from items -- where id = 1',
    "update items set name = 'where'",
    'update items set name = (select name from items where id = 1)',
    'with x as (select 1) delete from items',
]);

test('filtered updates and deletes run without confirmation', function () {
    ($this->query)("update items set name = 'z' where id = 1")->assertOk()->assertJsonPath('row_count', 1);
    ($this->query)('delete from items where id = 2')->assertOk();

    expect(($this->itemCount)())->toBe(1);
});

test('a confirmed destructive statement runs', function () {
    ($this->query)('delete from items', ['confirmed' => true])->assertOk()->assertJsonPath('row_count', 2);

    expect(($this->itemCount)())->toBe(0);
});

test('sql errors are sanitized', function () {
    $error = ($this->query)("select secret_value from nowhere where x = 'hunter2'")->assertStatus(422)->json('error');

    expect($error)->toStartWith('SQLSTATE[HY000]: no such table')
        ->not->toContain('hunter2')
        ->not->toContain('select');
});

test('other users cannot run queries', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('connections.query', $this->connection), ['sql' => 'select 1'])
        ->assertForbidden();
});

test('the application sqlite database is blocked on save, test and query', function () {
    config(['database.connections.sqlite.database' => $this->path]);
    $payload = ['name' => 'App', 'driver' => 'sqlite', 'database' => $this->path];

    ($this->query)('select 1')->assertStatus(422)->assertJsonPath('error', 'Connecting to the application database is not allowed.');
    $this->postJson(route('connections.test'), $payload)->assertJsonValidationErrors('database');
    $this->postJson(route('connections.store'), $payload)->assertJsonValidationErrors('database');

    config(['tabstack.allow_app_database' => true]);
    ($this->query)('select 1')->assertOk();
});

test('sqlite files outside the allowed directories are blocked', function () {
    config(['tabstack.sqlite_allowed_dirs' => [storage_path()]]);

    ($this->query)('select 1')->assertStatus(422)->assertJsonPath('error', 'SQLite database is outside the allowed directories.');

    config(['tabstack.sqlite_allowed_dirs' => [dirname($this->path)]]);
    ($this->query)('select 1')->assertOk();
});

test('connection failures are sanitized and logged without credentials', function () {
    Log::spy();
    $connection = DatabaseConnection::factory()->for($this->user)->create([
        'port' => '1', 'username' => 'dbuser_zz', 'password' => 'hunter2secret',
    ]);

    $this->actingAs($this->user)
        ->postJson(route('connections.query', $connection), ['sql' => 'select 1'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Connection refused or server unreachable.');

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context) => ! str_contains((string) json_encode($context), 'hunter2secret')
            && ! str_contains((string) json_encode($context), 'dbuser_zz')
    );
});

test('overwriting statements and always-true predicates require confirmation', function (string $sql) {
    ($this->query)($sql)->assertStatus(409)->assertJsonPath('requires_confirmation', true);

    expect(($this->itemCount)())->toBe(2);
})->with([
    'replace into items values (1, \'z\')',
    'insert or replace into items values (1, \'z\')',
    'update or replace items set id = 2 where id = 1',
    'with x as (select 1) replace into items values (1, \'z\')',
    'create or replace view v as select 1',
    "vacuum into 'copy.sqlite'",
    'delete from items where 1=1',
    'delete from items where 1',
    'delete from items where true',
    "delete from items where 'a' = 'a'",
    'delete from items where id = id',
    'delete from items where (1 = 1) and 2 > 1',
    'delete from items where id = 1 or 1=1',
    "update items set name = 'z' where 1=1 returning id",
]);

test('real predicates and the replace function run without confirmation', function (string $sql) {
    ($this->query)($sql)->assertOk();
})->with([
    "select replace(name, 'a', 'b') from items",
    "update items set name = replace(name, 'a', 'b') where id = 1",
    'delete from items where 1=1 and id = 99',
    'delete from items where id = 99 or 1=0',
    "delete from items where 'a' = 'b'",
    "delete from items where name = 'zz'",
]);

test('attach is rejected on sqlite even when confirmed', function (string $sql) {
    $target = $this->path.'-attached';

    ($this->query)(str_replace('?', $target, $sql), ['confirmed' => true])
        ->assertStatus(422)
        ->assertJsonPath('error', 'ATTACH is not allowed on SQLite connections.');

    expect(file_exists($target))->toBeFalse();
})->with([
    "attach database '?' as other",
    "/* note */ ATTACH '?' AS other",
    "; attach '?' as other",
]);
