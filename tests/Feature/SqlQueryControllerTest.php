<?php

use App\Models\DatabaseConnection;
use App\Models\User;
use App\Services\DynamicConnectionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.row_count', 2)
        ->assertJsonPath('results.0.columns', ['id', 'name'])
        ->assertJsonPath('results.0.rows.1.name', 'b')
        ->assertJsonPath('results.0.truncated', false)
        ->assertJsonStructure(['elapsed_ms', 'results' => [['elapsed_ms', 'sql', 'line']]]);
});

test('a script runs statement by statement', function () {
    ($this->query)("insert into items values (3, 'c');\nselect count(*) as n from items; -- done\n")
        ->assertOk()
        ->assertJsonCount(2, 'results')
        ->assertJsonPath('results.0.row_count', 1)
        ->assertJsonPath('results.0.columns', [])
        ->assertJsonPath('results.1.rows.0.n', 3)
        ->assertJsonPath('results.1.line', 2);
});

test('a destructive statement anywhere in a script needs confirmation', function (string $sql) {
    ($this->query)($sql)->assertStatus(409)->assertJsonPath('requires_confirmation', true);

    expect(($this->itemCount)())->toBe(2);

    ($this->query)($sql, ['confirmed' => true])->assertOk()->assertJsonCount(2, 'results');

    expect(($this->itemCount)())->toBe(0);
})->with([
    'select 1; delete from items',
    "-- it's\nselect 1; delete from items",
]);

test('a script stops at the first statement that fails and keeps the results before it', function () {
    $response = ($this->query)("insert into items values (3, 'c');\nselect * from nowhere;\ninsert into items values (4, 'd')")
        ->assertStatus(422)
        ->assertJsonPath('failed_statement', 2)
        ->assertJsonPath('line', 2)
        ->assertJsonCount(1, 'results');

    expect($response->json('error'))->toStartWith('SQLSTATE[HY000]: no such table');
    expect(($this->itemCount)())->toBe(3);
});

test('empty results keep their column names and repeated names are numbered', function () {
    ($this->query)('select id, name, id from items where id > 99')
        ->assertOk()
        ->assertJsonPath('results.0.columns', ['id', 'name', 'id (2)'])
        ->assertJsonPath('results.0.rows', []);

    ($this->query)('select 1 as a, 2 as a')
        ->assertOk()
        ->assertJsonPath('results.0.rows.0', ['a' => 1, 'a (2)' => 2]);
});

test('binary values are returned as hexadecimal', function () {
    ($this->query)("select x'00ff10' as raw, 'text' as plain")
        ->assertOk()
        ->assertJsonPath('results.0.rows.0', ['raw' => '0x00ff10', 'plain' => 'text']);
});

test('a result set is cut off at the row limit', function () {
    (new PDO('sqlite:'.$this->path))->exec(
        'insert into items (name) with recursive n(i) as (select 1 union all select i + 1 from n where i < 150) select i from n'
    );

    ($this->query)('select * from items', ['limit' => 100])
        ->assertOk()
        ->assertJsonPath('results.0.truncated', true)
        ->assertJsonPath('results.0.row_count', 100)
        ->assertJsonCount(100, 'results.0.rows');

    ($this->query)('select * from items', ['limit' => 500])->assertOk()->assertJsonPath('results.0.truncated', false);
    ($this->query)('select * from items', ['limit' => 7])->assertJsonValidationErrors('limit');
});

test('named parameters are bound to the statements that use them', function () {
    ($this->query)('select name from items where id = :id or name = :name order by id; select :name as n', [
        'bindings' => ['id' => '2', 'name' => 'a', 'unused' => 'x'],
    ])
        ->assertOk()
        ->assertJsonPath('results.0.rows', [['name' => 'a'], ['name' => 'b']])
        ->assertJsonPath('results.1.rows.0.n', 'a');
});

test('parameter values are bound exactly as sent', function (mixed $value, mixed $expected) {
    ($this->query)("select :v as v, ':v' as text, typeof(:v) as type", ['bindings' => ['v' => $value]])
        ->assertOk()
        ->assertJsonPath('results.0.rows.0.v', $expected)
        ->assertJsonPath('results.0.rows.0.text', ':v');
})->with([
    'surrounding whitespace' => ["  x\n", "  x\n"],
    'empty string' => ['', ''],
    'null' => [null, null],
    'whole number' => ['42', 42],
    'leading zero stays text' => ['007', '007'],
]);

test('a statement with a parameter that has no value is not run', function () {
    ($this->query)("insert into items values (3, 'c'); select :missing")
        ->assertStatus(422)
        ->assertJsonPath('error', 'Line 1: No value was given for :missing.');

    expect(($this->itemCount)())->toBe(2);

    ($this->query)('select :v', ['bindings' => ['v' => ['x']]])->assertJsonValidationErrors('bindings');
});

test('triggers with a body can be created', function () {
    ($this->query)("create trigger tag after insert on items begin update items set name = name || '!' where id = new.id; end")
        ->assertOk();
    ($this->query)("insert into items values (3, 'c')")->assertOk();

    expect((new PDO('sqlite:'.$this->path))->query('select name from items where id = 3')->fetchColumn())->toBe('c!');
});

test('a transaction left open is rolled back with a notice', function () {
    $notice = ($this->query)("begin; insert into items values (3, 'c')")->assertOk()->json('notice');

    expect($notice)->toContain('rolled back');
    expect(($this->itemCount)())->toBe(2);

    ($this->query)("begin; insert into items values (3, 'c'); commit")->assertOk()->assertJsonPath('notice', null);

    expect(($this->itemCount)())->toBe(3);
});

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
    ($this->query)("update items set name = 'z' where id = 1")->assertOk()->assertJsonPath('results.0.row_count', 1);
    ($this->query)('delete from items where id = 2')->assertOk();

    expect(($this->itemCount)())->toBe(1);
});

test('a confirmed destructive statement runs', function () {
    ($this->query)('delete from items', ['confirmed' => true])->assertOk()->assertJsonPath('results.0.row_count', 2);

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

test('attach is rejected inside a script too', function () {
    $target = $this->path.'-attached';

    ($this->query)("select 1; attach '{$target}' as other", ['confirmed' => true])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Line 1: ATTACH is not allowed on SQLite connections.');

    expect(file_exists($target))->toBeFalse();
});

test('runs are kept in the history of the connection', function () {
    ($this->query)('select * from items')->assertOk();
    ($this->query)("select 1; select * from nowhere where secret = 'hunter2'")->assertStatus(422);
    ($this->query)('delete from items')->assertStatus(409);

    $history = $this->actingAs($this->user)
        ->getJson(route('connections.history.index', $this->connection))
        ->assertOk()
        ->assertJsonCount(2, 'history')
        ->json('history');

    expect($history[0])->toMatchArray(['status' => 'error', 'statement_count' => 2])
        ->and($history[0]['error'])->toStartWith('SQLSTATE[HY000]: no such table')
        ->and($history[1])->toMatchArray(['sql_body' => 'select * from items', 'status' => 'ok', 'row_count' => 2, 'statement_count' => 1]);

    // Statements can hold secrets, so they are encrypted at rest.
    expect(DB::table('query_histories')->pluck('sql_body')->implode(' '))->not->toContain('hunter2');

    $this->deleteJson(route('connections.history.clear', $this->connection))->assertOk();
    $this->getJson(route('connections.history.index', $this->connection))->assertJsonCount(0, 'history');
});

test('other users cannot read or clear the history', function () {
    ($this->query)('select 1')->assertOk();
    $this->actingAs(User::factory()->create());

    $this->getJson(route('connections.history.index', $this->connection))->assertForbidden();
    $this->deleteJson(route('connections.history.clear', $this->connection))->assertForbidden();
});

test('explain returns a plan and runs nothing', function () {
    $this->actingAs($this->user)
        ->postJson(route('connections.explain', $this->connection), ['sql' => 'delete from items where name = :name', 'bindings' => ['name' => 'a']])
        ->assertOk()
        ->assertJsonPath('nodes.0.warning', 'Reads the whole table')
        ->assertJsonStructure(['nodes' => [['label', 'children']], 'columns', 'rows']);

    expect(($this->itemCount)())->toBe(2);
});

test('explain takes exactly one statement that is not an explain already', function (string $sql) {
    $this->actingAs($this->user)
        ->postJson(route('connections.explain', $this->connection), ['sql' => $sql])
        ->assertStatus(422)
        ->assertJsonStructure(['error']);
})->with(['select 1; select 2', 'explain select 1', "attach 'x' as other", 'select * from nowhere']);

test('cancelling a run that is not going reports nothing cancelled', function () {
    $this->actingAs($this->user)
        ->postJson(route('connections.query.cancel', $this->connection), ['query_id' => 'abcdefgh-1234'])
        ->assertOk()
        ->assertJsonPath('cancelled', false);
});

test('a read-only connection reads but refuses every write', function (string $sql) {
    $this->connection->update(['read_only' => true]);

    ($this->query)('select * from items')->assertOk()->assertJsonPath('results.0.row_count', 2);
    ($this->query)('pragma table_info(items)')->assertOk();
    ($this->query)($sql, ['confirmed' => true])->assertForbidden()->assertJsonStructure(['error']);

    expect(($this->itemCount)())->toBe(2);
})->with([
    "insert into items values (3, 'c')",
    'delete from items where id = 1',
    'drop table items',
    "with x as (select 1) insert into items values (3, 'c')",
    'select 1; delete from items where id = 1',
    'pragma writable_schema = 1',
    'pragma query_only(0)',
    'vacuum',
]);

test('a read-only connection is opened read-only by the database itself', function () {
    $this->connection->update(['read_only' => true]);

    $database = app(DynamicConnectionService::class)->connect($this->connection);

    expect(fn () => $database->statement('delete from items'))->toThrow(QueryException::class, 'readonly');
    expect(($this->itemCount)())->toBe(2);
});
