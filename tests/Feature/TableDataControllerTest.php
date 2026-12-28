<?php

use App\Models\DatabaseConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->path = tempSqliteDatabase(
        'create table items (id integer primary key, name text)',
        "insert into items values (3, 'c'), (1, 'a'), (2, 'b')",
        'create table pairs (a integer, b integer, primary key (b, a)) without rowid',
        'insert into pairs values (1, 2), (2, 1), (1, 1)',
        'create table logs (message text, level integer)',
        "insert into logs values ('c', 1), ('a', 2), ('b', 3)",
        'create table people (id integer primary key, email text not null unique, nickname text)',
        "insert into people values (1, 'a@x.test', 'a'), (2, 'b@x.test', 'b')",
        'create table grades (student integer, course text, grade text, primary key (student, course))',
        "insert into grades values (1, 'math', 'C'), (1, 'art', 'C'), (2, 'math', 'C')",
    );
    $this->user = User::factory()->create();
    $this->connection = DatabaseConnection::factory()->sqlite()->for($this->user)->create(['database' => $this->path]);
    $this->rows = fn (string $table, array $query = []) => $this->actingAs($this->user)
        ->getJson(route('connections.tables.rows', [$this->connection, $table, ...$query]));
    $this->edit = fn (string $table, array $body) => $this->actingAs($this->user)
        ->patchJson(route('connections.tables.rows.update', [$this->connection, $table]), $body);
    $this->select = fn (string $sql) => (new PDO('sqlite:'.$this->path))->query($sql)->fetchAll(PDO::FETCH_COLUMN);
});

afterEach(function () {
    @unlink($this->path);
});

test('rows are paginated in primary key order', function () {
    ($this->rows)('items', ['per_page' => 2, 'page' => 1])
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('rows.0.id', 1)
        ->assertJsonPath('rows.1.id', 2);

    ($this->rows)('items', ['per_page' => 2, 'page' => 2])->assertJsonPath('rows.0.id', 3);
});

test('composite primary keys order by key sequence', function () {
    $rows = ($this->rows)('pairs')->assertOk()->json('rows');

    expect(array_map(fn (array $row) => [$row['b'], $row['a']], $rows))->toBe([[1, 1], [1, 2], [2, 1]]);
});

test('tables without a primary key are ordered by the first column', function () {
    $rows = ($this->rows)('logs')->assertOk()->json('rows');

    expect(array_column($rows, 'message'))->toBe(['a', 'b', 'c']);
});

test('per_page is capped at 200', function () {
    ($this->rows)('items', ['per_page' => 200])->assertOk();
    ($this->rows)('items', ['per_page' => 201])->assertJsonValidationErrors('per_page');
});

test('unknown tables return 404', function (string $table) {
    ($this->rows)($table)->assertNotFound();
})->with(['missing', 'main.items', 'sqlite_master']);

test('other users cannot read rows', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('connections.tables.rows', [$this->connection, 'items']))
        ->assertForbidden();
});

test('rows include the primary key columns', function (string $table, array $columns) {
    ($this->rows)($table)->assertOk()->assertJsonPath('primary_key_columns', $columns);
})->with([
    'single' => ['people', ['id']],
    'composite' => ['pairs', ['b', 'a']],
    'none' => ['logs', []],
]);

test('a cell is updated by a single primary key', function () {
    ($this->edit)('people', ['primary_key' => ['id' => 2], 'column' => 'nickname', 'value' => 'bee'])
        ->assertOk()
        ->assertJsonPath('updated', 1)
        ->assertJsonPath('row.nickname', 'bee');

    expect(($this->select)('select nickname from people order by id'))->toBe(['a', 'bee']);
});

test('a cell is updated by a composite primary key', function () {
    ($this->edit)('grades', ['primary_key' => ['course' => 'math', 'student' => 1], 'column' => 'grade', 'value' => 'A'])
        ->assertOk()
        ->assertJsonPath('updated', 1);

    expect(($this->select)('select student || course || grade from grades order by student, course'))
        ->toBe(['1artC', '1mathA', '2mathC']);
});

test('values are stored exactly as sent', function (?string $value) {
    ($this->edit)('people', ['primary_key' => ['id' => 1], 'column' => 'nickname', 'value' => $value])
        ->assertOk()
        ->assertJsonPath('row.nickname', $value);

    expect(($this->select)('select nickname from people where id = 1'))->toBe([$value]);
})->with(['null' => [null], 'empty string' => [''], 'surrounding whitespace' => ["  a\n"]]);

test('tables without a primary key cannot be edited', function () {
    ($this->edit)('logs', ['primary_key' => ['message' => 'a'], 'column' => 'level', 'value' => 9])
        ->assertUnprocessable()
        ->assertJsonPath('error', 'Table has no primary key and cannot be edited inline');

    expect(($this->select)('select level from logs where level = 9'))->toBe([]);
});

test('editing an unknown table returns 404', function (string $table) {
    ($this->edit)($table, ['primary_key' => ['id' => 1], 'column' => 'name', 'value' => 'x'])->assertNotFound();
})->with(['missing', 'main.items', 'sqlite_master']);

test('unknown columns are rejected', function (string $column) {
    ($this->edit)('people', ['primary_key' => ['id' => 1], 'column' => $column, 'value' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('error', 'Unknown column.');
})->with(['missing', 'nickname" = 1 --', 'NICKNAME']);

test('the primary key must match the table exactly', function (array $primaryKey) {
    ($this->edit)('grades', ['primary_key' => $primaryKey, 'column' => 'grade', 'value' => 'A'])
        ->assertUnprocessable();

    expect(($this->select)("select grade from grades where grade = 'A'"))->toBe([]);
})->with([
    'missing key' => [['student' => 1]],
    'extra key' => [['student' => 1, 'course' => 'math', 'grade' => 'C']],
    'wrong key' => [['student' => 1, 'grade' => 'C']],
    'null value' => [['student' => 1, 'course' => null]],
    'array value' => [['student' => [1, 2], 'course' => 'math']],
    'empty' => [[]],
]);

test('the value must be present and scalar', function (array $body) {
    ($this->edit)('people', ['primary_key' => ['id' => 1], 'column' => 'nickname', ...$body])
        ->assertJsonValidationErrors('value');
})->with(['absent' => [[]], 'array' => [['value' => ['x']]]]);

test('editing a row that no longer exists returns 404', function () {
    ($this->edit)('people', ['primary_key' => ['id' => 99], 'column' => 'nickname', 'value' => 'x'])->assertNotFound();
});

test('constraint violations return a sanitized error', function (?string $value, string $constraint) {
    $error = ($this->edit)('people', ['primary_key' => ['id' => 2], 'column' => 'email', 'value' => $value])
        ->assertUnprocessable()
        ->json('error');

    expect($error)->toStartWith('SQLSTATE[23000]: ')->toContain($constraint)
        ->not->toContain('update')->not->toContain($this->path);
    expect(($this->select)('select email from people where id = 2'))->toBe(['b@x.test']);
})->with(['not null' => [null, 'NOT NULL'], 'unique' => ['a@x.test', 'UNIQUE']]);

test('other users cannot edit rows', function (array $body) {
    $this->actingAs(User::factory()->create())
        ->patchJson(route('connections.tables.rows.update', [$this->connection, 'people']), $body)
        ->assertForbidden();

    expect(($this->select)('select nickname from people where id = 1'))->toBe(['a']);
})->with([
    'valid body' => [['primary_key' => ['id' => 1], 'column' => 'nickname', 'value' => 'x']],
    'invalid body' => [[]],
]);

test('update errors redact connection details', function () {
    (new PDO('sqlite:'.$this->path))->exec(
        "create trigger guard before update on people begin select raise(abort, 'denied for {$this->path}'); end"
    );

    ($this->edit)('people', ['primary_key' => ['id' => 1], 'column' => 'nickname', 'value' => 'z'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'SQLSTATE[23000]: denied for [redacted]');
});
