<?php

/*
 * These tests need real servers, so they are skipped unless told where one is:
 *
 *   TABSTACK_TEST_MYSQL=mysql://root:secret@127.0.0.1:3306/any_database
 *   TABSTACK_TEST_PGSQL=pgsql://postgres:secret@127.0.0.1:5432/any_database
 *   TABSTACK_TEST_CA=/path/to/ca.pem   (optional: the CA both servers' certificates
 *                                       are signed by, to test the TLS modes)
 *
 * The user must be allowed to create databases (MySQL) or schemas (PostgreSQL).
 * Everything is created under a random name and dropped again afterwards.
 */

use App\Models\DatabaseConnection;
use App\Models\User;
use App\Services\DynamicConnectionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * @return array{driver: string, host: string, port: string, database: string, username: string, password: ?string}|null
 */
function driverTarget(string $driver): ?array
{
    $url = getenv('TABSTACK_TEST_'.strtoupper($driver));
    $parts = $url ? parse_url($url) : false;

    if (! is_array($parts)) {
        return null;
    }

    return [
        'driver' => $driver,
        'host' => $parts['host'] ?? '127.0.0.1',
        'port' => (string) ($parts['port'] ?? ($driver === 'mysql' ? 3306 : 5432)),
        'database' => ltrim($parts['path'] ?? '', '/'),
        'username' => urldecode($parts['user'] ?? ''),
        'password' => isset($parts['pass']) ? urldecode($parts['pass']) : null,
    ];
}

function driverPdo(array $target, ?string $database = null): PDO
{
    $database ??= $target['database'];
    $dsn = $target['driver'] === 'mysql'
        ? "mysql:host={$target['host']};port={$target['port']};dbname={$database}"
        : "pgsql:host={$target['host']};port={$target['port']};dbname={$database}";

    return new PDO($dsn, $target['username'], $target['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * A saved connection that looks at a freshly seeded scratch database (MySQL)
 * or schema (PostgreSQL).
 */
function seededConnection(string $driver, User $user): DatabaseConnection
{
    $target = driverTarget($driver);

    if ($target === null) {
        test()->markTestSkipped("Set TABSTACK_TEST_{$driver} to run this against a real server.");
    }

    $scratch = 'tabstack_'.strtolower(Str::random(10));
    test()->scratch[] = [$target, $scratch];

    if ($driver === 'mysql') {
        driverPdo($target)->exec("create database `{$scratch}`");
        $pdo = driverPdo($target, $scratch);
        $statements = [
            'create table authors (id int auto_increment primary key, name varchar(100) not null, born date null)',
            'create table books (id int auto_increment primary key, author_id int not null, title varchar(200), price decimal(8,2), cover blob, constraint books_author foreign key (author_id) references authors (id))',
            'create index books_title on books (title)',
            'create view book_titles as select id, title from books',
            'create function double_it(n int) returns int deterministic return n * 2',
            "insert into authors (name, born) values ('Ann', '1970-01-02'), ('Bob', null), ('carl', '1980-05-06')",
            "insert into books (author_id, title, price, cover) values (1, 'Alpha', 10.50, x'00ff10'), (1, '100% wool_y', 5, null), (2, null, 12.5, null)",
            'create table numbers (id int primary key, label varchar(20))',
            'insert into numbers with recursive n (i) as (select 1 union all select i + 1 from n where i < 3000) select i, concat(\'n\', i) from n',
        ];
        $pdo->exec('set session cte_max_recursion_depth = 5000');
    } else {
        $pdo = driverPdo($target);
        $pdo->exec("create schema \"{$scratch}\"");
        $pdo->exec("set search_path to \"{$scratch}\"");
        $statements = [
            'create table authors (id serial primary key, name varchar(100) not null, born date)',
            'create table books (id serial primary key, author_id int not null constraint books_author references authors (id), title varchar(200), price numeric(8,2), cover bytea)',
            'create index books_title on books (title)',
            'create view book_titles as select id, title from books',
            "create function double_it(n int) returns int language sql immutable as 'select n * 2'",
            "insert into authors (name, born) values ('Ann', '1970-01-02'), ('Bob', null), ('carl', '1980-05-06')",
            "insert into books (author_id, title, price, cover) values (1, 'Alpha', 10.50, '\\x00ff10'), (1, '100% wool_y', 5, null), (2, null, 12.5, null)",
            'create table numbers (id int primary key, label varchar(20))',
            "insert into numbers select i, 'n' || i from generate_series(1, 3000) i",
        ];
    }

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    return DatabaseConnection::factory()->for($user)->create([
        ...$target,
        'database' => $driver === 'mysql' ? $scratch : $target['database'],
        'active_schema' => $driver === 'mysql' ? null : $scratch,
    ]);
}

beforeEach(function () {
    $this->scratch = [];
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->run = fn (DatabaseConnection $connection, string $sql, array $extra = []) => $this
        ->postJson(route('connections.query', $connection), ['sql' => $sql, ...$extra]);
    $this->rows = fn (DatabaseConnection $connection, string $table, array $query = []) => $this
        ->getJson(route('connections.tables.rows', [$connection, $table, ...$query]));
    $this->filter = fn (DatabaseConnection $connection, string $table, array $filters, array $query = []) => ($this->rows)(
        $connection, $table, ['filters' => json_encode($filters), ...$query],
    );
});

afterEach(function () {
    foreach (DB::getConnections() as $name => $connection) {
        if (str_starts_with($name, 'dynamic_')) {
            DB::purge($name);
        }
    }

    foreach ($this->scratch as [$target, $scratch]) {
        driverPdo($target)->exec($target['driver'] === 'mysql'
            ? "drop database if exists `{$scratch}`"
            : "drop schema if exists \"{$scratch}\" cascade");
    }
});

test('the explorer lists tables, views, routines and schemas', function (string $driver) {
    $connection = seededConnection($driver, $this->user);

    $overview = $this->getJson(route('connections.schema', $connection))->assertOk()->json();

    expect(array_column($overview['tables'], 'name'))->toBe(['authors', 'books', 'numbers'])
        ->and(array_column($overview['views'], 'name'))->toBe(['book_titles'])
        ->and(array_column($overview['views'][0]['columns'], 'name'))->toBe(['id', 'title'])
        ->and($overview['routines'][0])->toMatchArray(['name' => 'double_it', 'type' => 'function'])
        ->and($overview['routines'][0]['signature'])->toContain('n')
        ->and($overview['schemas'])->toContain($overview['schema']);

    $this->getJson(route('connections.definition', [$connection, 'kind' => 'function', 'name' => 'double_it']))
        ->assertOk()
        ->assertJsonPath('definition', fn (string $sql) => str_contains(strtolower($sql), 'double_it') && str_contains($sql, 'n * 2'));

    $this->getJson(route('connections.definition', [$connection, 'kind' => 'view', 'name' => 'book_titles']))
        ->assertOk()
        ->assertJsonPath('definition', fn (string $sql) => str_starts_with($sql, 'CREATE VIEW') && str_contains($sql, 'books'));

    $this->getJson(route('connections.definition', [$connection, 'kind' => 'view', 'name' => 'missing']))->assertNotFound();
})->with(['mysql', 'pgsql']);

test('rows are filtered, searched and sorted', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    $titles = fn ($response) => array_column($response->assertOk()->json('rows'), 'title');
    $names = fn ($response) => array_column($response->assertOk()->json('rows'), 'name');

    expect($names(($this->filter)($connection, 'authors', [['column' => 'name', 'operator' => 'contains', 'value' => 'AN']])))->toBe(['Ann'])
        ->and($names(($this->filter)($connection, 'authors', [['column' => 'name', 'operator' => 'starts_with', 'value' => 'c']])))->toBe(['carl'])
        ->and($names(($this->filter)($connection, 'authors', [['column' => 'born', 'operator' => 'is_null']])))->toBe(['Bob'])
        ->and($names(($this->filter)($connection, 'authors', [['column' => 'born', 'operator' => 'contains', 'value' => '1980']])))->toBe(['carl'])
        ->and($names(($this->filter)($connection, 'authors', [['column' => 'id', 'operator' => 'in', 'value' => '1, 3']])))->toBe(['Ann', 'carl'])
        ->and($names(($this->filter)($connection, 'authors', [['column' => 'id', 'operator' => '>=', 'value' => '2']], ['sort' => 'name', 'direction' => 'desc'])))->toBe(['carl', 'Bob'])
        // % and _ are text here, not wildcards.
        ->and($titles(($this->filter)($connection, 'books', [['column' => 'title', 'operator' => 'contains', 'value' => '0% wool_']])))->toBe(['100% wool_y'])
        ->and($titles(($this->filter)($connection, 'books', [['column' => 'title', 'operator' => 'contains', 'value' => '_']])))->toBe(['100% wool_y'])
        ->and($titles(($this->filter)($connection, 'books', [['column' => '*', 'operator' => 'contains', 'value' => '12.5']])))->toBe([null])
        ->and($names(($this->filter)(
            $connection, 'authors',
            [['column' => 'name', 'operator' => '=', 'value' => 'Ann'], ['column' => 'name', 'operator' => '=', 'value' => 'Bob']],
            ['match' => 'any'],
        )))->toBe(['Ann', 'Bob']);

    ($this->filter)($connection, 'authors', [['column' => 'id', 'operator' => 'contains', 'value' => '1']])->assertJsonPath('total', 1);
    ($this->rows)($connection, 'book_titles')->assertOk()->assertJsonPath('kind', 'view')->assertJsonPath('primary_key_columns', []);
    ($this->rows)($connection, 'books')->assertOk()
        ->assertJsonPath('rows.0.cover', '0x00ff10')
        ->assertJsonPath('foreign_keys.0.foreign_table', 'authors')
        ->assertJsonPath('foreign_keys.0.columns', ['author_id'])
        ->assertJsonPath('columns.0.auto_increment', true);
})->with(['mysql', 'pgsql']);

test('a filter value the column cannot hold gives a readable error on postgresql', function () {
    $connection = seededConnection('pgsql', $this->user);

    $error = ($this->filter)($connection, 'authors', [['column' => 'id', 'operator' => '=', 'value' => 'abc']])
        ->assertStatus(422)
        ->json('error');

    expect($error)->toStartWith('SQLSTATE[22P02]');
});

test('edited, added and removed rows are committed together', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    $commit = fn (array $changes) => $this->postJson(route('connections.tables.changes', [$connection, 'authors']), $changes);
    $names = fn () => array_column(($this->rows)($connection, 'authors')->json('rows'), 'name');

    $preview = $commit([
        'dry_run' => true,
        'updates' => [['primary_key' => ['id' => 1], 'values' => ['name' => "O'Hara"]]],
        'deletes' => [['primary_key' => ['id' => 3]]],
    ])->assertOk()->json('statements');

    expect($preview)->toHaveCount(2)
        ->and($preview[0])->toContain('delete from')
        ->and($preview[1])->toContain("O''Hara")
        ->and($names())->toBe(['Ann', 'Bob', 'carl']);

    $commit([
        'updates' => [['primary_key' => ['id' => 1], 'values' => ['name' => "O'Hara", 'born' => null]]],
        'inserts' => [['values' => ['name' => ' Dee ']]],
        'deletes' => [['primary_key' => ['id' => 3]]],
    ])->assertOk()->assertJson(['updated' => 1, 'inserted' => 1, 'deleted' => 1]);

    expect($names())->toBe(["O'Hara", 'Bob', ' Dee ']);

    // The second change violates NOT NULL, so the first must not stay either.
    $error = $commit([
        'updates' => [
            ['primary_key' => ['id' => 2], 'values' => ['name' => 'Changed']],
            ['primary_key' => ['id' => 1], 'values' => ['name' => null]],
        ],
    ])->assertStatus(422)->json('error');

    expect($error)->toStartWith('SQLSTATE[23')->toEndWith('Nothing was changed.')
        ->and($names())->toBe(["O'Hara", 'Bob', ' Dee ']);

    // Author 1 still has books.
    $commit(['deletes' => [['primary_key' => ['id' => 1]]]])->assertStatus(422);
    $commit(['deletes' => [['primary_key' => ['id' => 999]]]])->assertNotFound();
})->with(['mysql', 'pgsql']);

test('the structure of a table comes with its create statement', function (string $driver) {
    $connection = seededConnection($driver, $this->user);

    $structure = $this->getJson(route('connections.tables.structure', [$connection, 'books']))->assertOk()->json();

    expect($structure['kind'])->toBe('table')
        ->and(array_column($structure['columns'], 'name'))->toBe(['id', 'author_id', 'title', 'price', 'cover'])
        ->and($structure['columns'][0])->toMatchArray(['primary' => true, 'auto_increment' => true, 'nullable' => false])
        ->and(collect($structure['indexes'])->firstWhere('name', 'books_title')['columns'])->toBe(['title'])
        ->and($structure['foreign_keys'][0])->toMatchArray(['name' => 'books_author', 'columns' => ['author_id'], 'foreign_table' => 'authors', 'foreign_columns' => ['id']])
        ->and($structure['ddl'])->toContain('CREATE TABLE')->toContain('books_author');

    $this->getJson(route('connections.tables.structure', [$connection, 'book_titles']))
        ->assertOk()
        ->assertJsonPath('kind', 'view')
        ->assertJsonPath('ddl', fn (string $sql) => str_starts_with($sql, 'CREATE VIEW'));

    $relations = collect($this->getJson(route('connections.relations', $connection))->assertOk()->json('tables'))->keyBy('name');

    expect($relations['books']['primary_key'])->toBe(['id'])
        ->and($relations['books']['foreign_keys'][0]['foreign_table'])->toBe('authors')
        ->and($relations['authors']['foreign_keys'])->toBe([]);
})->with(['mysql', 'pgsql']);

test('tables are truncated, renamed and dropped', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    $tables = fn () => array_column($this->getJson(route('connections.schema', $connection))->json('tables'), 'name');

    $this->postJson(route('connections.tables.truncate', [$connection, 'numbers']))->assertStatus(409);
    ($this->rows)($connection, 'numbers')->assertJsonPath('total', 3000);

    $this->postJson(route('connections.tables.truncate', [$connection, 'numbers']), ['confirmed' => true])->assertOk();
    ($this->rows)($connection, 'numbers')->assertJsonPath('total', 0);

    // Referenced by books, and never cascaded.
    $this->postJson(route('connections.tables.truncate', [$connection, 'authors']), ['confirmed' => true])->assertStatus(422);
    ($this->rows)($connection, 'books')->assertJsonPath('total', 3);

    $this->postJson(route('connections.tables.rename', [$connection, 'numbers']), ['name' => 'figures'])->assertOk();
    $this->postJson(route('connections.tables.rename', [$connection, 'figures']), ['name' => 'books'])->assertStatus(422);
    $this->postJson(route('connections.tables.rename', [$connection, 'figures']), ['name' => 'bad name;'])->assertStatus(422);

    expect($tables())->toBe(['authors', 'books', 'figures']);

    $this->deleteJson(route('connections.tables.destroy', [$connection, 'figures']), ['confirmed' => true])->assertOk();
    $this->deleteJson(route('connections.tables.destroy', [$connection, 'book_titles']), ['confirmed' => true])->assertOk();
    $this->deleteJson(route('connections.tables.destroy', [$connection, 'missing']), ['confirmed' => true])->assertNotFound();

    expect($tables())->toBe(['authors', 'books']);
})->with(['mysql', 'pgsql']);

test('a long result set is cut off and the script goes on', function (string $driver) {
    $connection = seededConnection($driver, $this->user);

    ($this->run)($connection, 'select * from numbers order by id; select count(*) as n from numbers; select id, id from numbers where id < 0', ['limit' => 100])
        ->assertOk()
        ->assertJsonPath('results.0.truncated', true)
        ->assertJsonCount(100, 'results.0.rows')
        ->assertJsonPath('results.0.rows.99.id', 100)
        ->assertJsonPath('results.0.columns', ['id', 'label'])
        ->assertJsonPath('results.1.rows.0.n', 3000)
        ->assertJsonPath('results.2.columns', ['id', 'id (2)'])
        ->assertJsonPath('results.2.rows', []);

    ($this->run)($connection, 'select id as a, label as a from numbers where id = 7')
        ->assertOk()
        ->assertJsonPath('results.0.rows.0', ['a' => 7, 'a (2)' => 'n7']);
})->with(['mysql', 'pgsql']);

test('parameters work as values and after limit', function (string $driver) {
    $connection = seededConnection($driver, $this->user);

    ($this->run)($connection, 'select label from numbers where id > :after order by id limit :count', ['bindings' => ['after' => '10', 'count' => '2']])
        ->assertOk()
        ->assertJsonPath('results.0.rows', [['label' => 'n11'], ['label' => 'n12']]);

    ($this->run)($connection, 'select name from authors where name = :name', ['bindings' => ['name' => 'Bob']])
        ->assertOk()
        ->assertJsonPath('results.0.rows', [['name' => 'Bob']]);
})->with(['mysql', 'pgsql']);

test('transactions inside a run are honoured and an open one is rolled back', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    $start = $driver === 'mysql' ? 'start transaction' : 'begin';
    $count = fn () => ($this->run)($connection, 'select count(*) as n from authors')->json('results.0.rows.0.n');

    ($this->run)($connection, "{$start}; insert into authors (name) values ('Tx'); select count(*) as n from authors; commit")
        ->assertOk()
        ->assertJsonPath('results.2.rows.0.n', 4)
        ->assertJsonPath('notice', null);

    expect($count())->toBe(4);

    $notice = ($this->run)($connection, "{$start}; insert into authors (name) values ('Lost')")->assertOk()->json('notice');

    expect($notice)->toContain('rolled back')
        ->and($count())->toBe(4);
})->with(['mysql', 'pgsql']);

test('a statement that runs too long is stopped by the server', function (string $driver) {
    config(['tabstack.query_timeout' => 1]);
    $connection = seededConnection($driver, $this->user);

    $started = microtime(true);
    $error = ($this->run)($connection, 'select count(*) from numbers a, numbers b, numbers c')->assertStatus(422)->json('error');

    expect($error)->toStartWith($driver === 'mysql' ? 'SQLSTATE[HY000]' : 'SQLSTATE[57014]')
        ->and(microtime(true) - $started)->toBeLessThan(10);
})->with(['mysql', 'pgsql']);

test('explain gives a plan and runs nothing', function (string $driver) {
    $connection = seededConnection($driver, $this->user);

    $plan = $this->postJson(route('connections.explain', $connection), [
        'sql' => 'delete from books where title = :title',
        'bindings' => ['title' => 'Alpha'],
    ])->assertOk()->json();

    expect($plan['nodes'])->not->toBeEmpty()
        ->and($plan['nodes'][0]['label'])->toBeString()->not->toBe('');

    ($this->rows)($connection, 'books')->assertJsonPath('total', 3);
})->with(['mysql', 'pgsql']);

test('the workspace switches between databases or schemas', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    [$target, $scratch] = $this->scratch[0];
    $home = $driver === 'mysql' ? $target['database'] : 'public';
    $switch = fn (string $schema) => $this->putJson(route('connections.schema.switch', $connection), ['schema' => $schema]);

    $this->postJson(route('connections.tabs.store', $connection), ['type' => 'table', 'label' => 'books', 'table_name' => 'books'])->assertCreated();

    $switch('no_such_'.Str::random(6))->assertStatus(422);
    $switch($home)->assertOk();

    $overview = $this->getJson(route('connections.schema', $connection))->assertOk()->json();

    expect($overview['schema'])->toBe($home)
        ->and(array_column($overview['tables'], 'name'))->not->toContain('books')
        ->and($overview['schemas'])->toContain($scratch);

    // Each database or schema keeps its own tabs.
    $this->getJson(route('connections.tabs.index', $connection))->assertJsonCount(0, 'tabs');

    $switch($scratch)->assertOk();
    $this->getJson(route('connections.tabs.index', $connection))->assertJsonCount(1, 'tabs');
    ($this->rows)($connection->refresh(), 'books')->assertOk()->assertJsonPath('total', 3);
})->with(['mysql', 'pgsql']);

test('a dropped database or schema sends the workspace back to the default one', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    [$target] = $this->scratch[0];
    $gone = 'tabstack_gone_'.strtolower(Str::random(6));

    driverPdo($target)->exec($driver === 'mysql' ? "create database `{$gone}`" : "create schema \"{$gone}\"");
    $this->putJson(route('connections.schema.switch', $connection), ['schema' => $gone])->assertOk();
    driverPdo($target)->exec($driver === 'mysql' ? "drop database `{$gone}`" : "drop schema \"{$gone}\"");

    $this->getJson(route('connections.schema', $connection->refresh()))->assertOk();

    expect($connection->refresh()->active_schema)->toBeNull();
})->with(['mysql', 'pgsql']);

test('the server itself refuses writes on a read-only connection', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    $connection->update(['read_only' => true]);

    $database = app(DynamicConnectionService::class)->connect($connection);

    expect(fn () => $database->statement("insert into authors (name) values ('x')"))->toThrow(QueryException::class)
        ->and(fn () => $database->statement('create table sneaky (id int)'))->toThrow(QueryException::class);

    ($this->run)($connection, 'select count(*) as n from authors')->assertOk()->assertJsonPath('results.0.rows.0.n', 3);
    ($this->run)($connection, "update authors set name = 'x' where id = 1")->assertForbidden();
    $this->postJson(route('connections.tables.changes', [$connection, 'authors']), ['deletes' => [['primary_key' => ['id' => 3]]]])->assertForbidden();
    $this->postJson(route('connections.tables.truncate', [$connection, 'numbers']), ['confirmed' => true])->assertForbidden();
})->with(['mysql', 'pgsql']);

test('tls modes encrypt and verify the connection', function (string $driver) {
    $connection = seededConnection($driver, $this->user);
    $ca = getenv('TABSTACK_TEST_CA');

    if (! $ca) {
        $this->markTestSkipped('Set TABSTACK_TEST_CA to test TLS.');
    }

    $encrypted = fn () => ($this->run)($connection->refresh(), $driver === 'mysql'
        ? "select variable_value <> '' as tls from performance_schema.session_status where variable_name = 'Ssl_cipher'"
        : 'select ssl as tls from pg_stat_ssl where pid = pg_backend_pid()')->assertOk()->json('results.0.rows.0.tls');

    $connection->update(['ssl_mode' => 'require']);
    expect((bool) $encrypted())->toBeTrue();

    $connection->update(['ssl_mode' => 'verify-full', 'ssl_ca' => file_get_contents($ca)]);
    expect((bool) $encrypted())->toBeTrue();

    // A certificate from another authority must not be accepted.
    $other = openssl_csr_sign(
        openssl_csr_new(['commonName' => 'Another CA'], $key, ['config' => dirname($ca).'/openssl.cnf']),
        null, $key, 1, ['config' => dirname($ca).'/openssl.cnf'],
    );
    openssl_x509_export($other, $pem);
    $connection->update(['ssl_ca' => $pem]);

    ($this->run)($connection->refresh(), 'select 1')
        ->assertStatus(422)
        ->assertJsonPath('error', 'Could not establish a secure (TLS) connection. Check the SSL mode and the CA certificate.');
})->with(['mysql', 'pgsql']);
