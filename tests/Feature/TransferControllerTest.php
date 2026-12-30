<?php

use App\Models\DatabaseConnection;
use App\Models\User;
use App\Services\Transfer\SqlStatementSplitter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->path = tempSqliteDatabase(
        'create table authors (id integer primary key, name text not null)',
        'create table books (id integer primary key, author_id integer not null references authors(id), title text, price real, cover blob)',
        'create index books_title on books (title)',
        'create table audit (note text)',
        "create trigger books_audit after insert on books begin insert into audit values (case when new.title is null then 'untitled' else new.title end); end",
        "insert into authors values (1, 'Ann; O''Hara'), (2, 'Bob')",
        "insert into books values (1, 1, 'Line one\nline two', 1.0, x'00ff10'), (2, 2, null, 12.5, null), (3, 2, '', null, null)",
    );
    $this->target = tempSqliteDatabase();
    $this->user = User::factory()->create();
    $this->connection = DatabaseConnection::factory()->sqlite()->for($this->user)->create(['database' => $this->path]);
    $this->other = DatabaseConnection::factory()->sqlite()->for($this->user)->create(['database' => $this->target]);

    $this->rows = fn (string $path, string $sql) => (new PDO('sqlite:'.$path))->query($sql)->fetchAll(PDO::FETCH_NUM);

    $this->dump = function (array $options = [], ?DatabaseConnection $connection = null) {
        return $this->actingAs($this->user)->postJson(route('connections.export.sql', $connection ?? $this->connection), [
            'tables' => [], 'content' => 'both', 'drop_if_exists' => true, 'if_not_exists' => false,
            'insert_mode' => 'insert', 'batch_size' => 2, 'transaction' => true,
            'disable_foreign_keys' => true, 'gzip' => false, ...$options,
        ]);
    };

    $this->csv = fn (array $options = []) => $this->actingAs($this->user)->postJson(route('connections.export.csv', $this->connection), [
        'table' => 'books', 'delimiter' => 'comma', 'null_as' => 'empty', 'header' => true,
        'bom' => false, 'crlf' => false, 'quote_all' => false, 'escape_formulas' => false, ...$options,
    ]);

    $this->file = fn (string $content, string $name = 'data.csv') => UploadedFile::fake()->createWithContent($name, $content);

    $this->importSql = fn (string $script, array $options = [], ?DatabaseConnection $connection = null) => $this->actingAs($this->user)
        ->post(route('connections.import.sql', $connection ?? $this->other), [
            'file' => ($this->file)($script, 'dump.sql'), 'mode' => 'atomic', 'confirmed' => true, ...$options,
        ], ['Accept' => 'application/json']);

    $this->importCsv = fn (string $content, array $options = []) => $this->actingAs($this->user)
        ->post(route('connections.import.csv', $this->connection), [
            'file' => ($this->file)($content), 'table' => 'authors', 'create' => false, 'if_exists' => 'fail',
            'add_id' => false, 'columns' => [['index' => 0, 'name' => 'id'], ['index' => 1, 'name' => 'name']],
            'delimiter' => 'comma', 'header' => true, 'encoding' => 'utf-8', 'null_as' => 'empty',
            'mode' => 'insert', 'empty_table' => false, ...$options,
        ], ['Accept' => 'application/json']);
});

afterEach(function () {
    @unlink($this->path);
    @unlink($this->target);
});

test('a dump restores the same data and schema into an empty database', function (bool $gzip) {
    $response = ($this->dump)(['gzip' => $gzip])->assertOk();
    $dump = $response->getFile()->getContent();

    ($this->importSql)($dump)->assertOk()->assertJsonPath('failed', 0);

    foreach (['select * from authors order by id', 'select id, author_id, title, price, typeof(price), hex(cover) from books order by id', 'select * from audit order by note', "select type, name from sqlite_master where name not like 'sqlite_%' order by name"] as $sql) {
        expect(($this->rows)($this->target, $sql))->toBe(($this->rows)($this->path, $sql));
    }

    // Running it again must work, because of DROP TABLE IF EXISTS.
    ($this->importSql)($dump)->assertOk()->assertJsonPath('failed', 0);
})->with([false, true]);

test('dump options control what is written', function () {
    $sql = ($this->dump)(['content' => 'structure', 'drop_if_exists' => false, 'if_not_exists' => true])->getFile()->getContent();

    expect($sql)->toContain('CREATE TABLE IF NOT EXISTS')->not->toContain('DROP TABLE')->not->toContain('INSERT INTO "books"');

    $sql = ($this->dump)(['content' => 'data', 'insert_mode' => 'ignore', 'transaction' => false, 'tables' => ['authors']])->getFile()->getContent();

    expect($sql)->toContain('INSERT OR IGNORE INTO "authors"')->not->toContain('CREATE TABLE')->not->toContain('"books"')->not->toContain('BEGIN;');
});

test('a dump rejects unknown tables', function () {
    ($this->dump)(['tables' => ['books', 'sqlite_master']])->assertStatus(422)->assertJsonPath('error', 'Unknown table: sqlite_master');
});

test('destructive SQL imports need confirmation', function () {
    ($this->importSql)('drop table if exists t;', ['confirmed' => false])
        ->assertStatus(409)
        ->assertJsonPath('requires_confirmation', true);
});

test('an atomic SQL import rolls back every statement on an error', function () {
    ($this->importSql)("create table t (a);\ninsert into t values (1);\ninsert into missing values (1);")
        ->assertOk()
        ->assertJsonPath('rolled_back', true)
        ->assertJsonPath('errors.0.line', 3);

    expect(($this->rows)($this->target, "select name from sqlite_master where name = 't'"))->toBe([]);
});

test('continue mode keeps going after a failed statement', function () {
    ($this->importSql)('create table t (a); insert into missing values (1); insert into t values (2);', ['mode' => 'continue'])
        ->assertOk()
        ->assertJsonPath('executed', 2)
        ->assertJsonPath('failed', 1);

    expect(($this->rows)($this->target, 'select a from t'))->toHaveCount(1);
});

test('SQL import refuses ATTACH on SQLite before running anything', function () {
    ($this->importSql)("create table t (a);\nattach database 'x.db' as x;")->assertStatus(422);

    expect(($this->rows)($this->target, "select name from sqlite_master where name = 't'"))->toBe([]);
});

test('the splitter respects quotes, comments, delimiters and trigger bodies', function (string $driver, string $script, int $count) {
    expect((new SqlStatementSplitter)->split($script, $driver))->toHaveCount($count);
})->with([
    'strings and comments' => ['sqlite', "select ';'; -- ;\n/* ; */ select \"a;b\"; -- trailing", 2],
    'mysql escapes' => ['mysql', "select 'a\\';b'; # ;\nselect `;`", 2],
    'mysql delimiter' => ['mysql', "DELIMITER ;;\ncreate procedure p() begin select 1; select 2; end;;\nDELIMITER ;\nselect 3;", 2],
    'mysql executable comment' => ['mysql', '/*!40101 SET NAMES utf8 */;', 1],
    'pgsql dollar quotes' => ['pgsql', 'do $x$ begin perform 1; end $x$; select $$;$$;', 2],
    'sqlite trigger' => ['sqlite', 'create trigger t after insert on a begin update b set c = case when 1 then 2 end; delete from d; end; select 1;', 2],
]);

test('a table is exported as CSV with the chosen format', function () {
    $csv = ($this->csv)(['null_as' => 'null'])->assertOk()->getFile()->getContent();

    expect($csv)->toStartWith("id,author_id,title,price,cover\n1,1,\"Line one\nline two\",1,0x00ff10\n2,2,NULL,12.5,NULL\n3,2,\"\",NULL,NULL\n");

    $csv = ($this->csv)(['delimiter' => 'semicolon', 'bom' => true, 'crlf' => true, 'header' => false])->getFile()->getContent();

    expect($csv)->toStartWith("\xEF\xBB\xBF1;1;")->toContain("\r\n");
});

test('CSV rows are inserted, skipped or updated', function () {
    ($this->importCsv)("id,name\n3,Cat\n4,\"Dee, the \"\"2nd\"\"\"\n")->assertOk()->assertJsonPath('imported', 2);
    ($this->importCsv)("id,name\n3,Changed\n5,Eve\n", ['mode' => 'skip'])->assertOk();

    expect(($this->rows)($this->path, 'select name from authors where id >= 3 order by id'))->toBe([['Cat'], ['Dee, the "2nd"'], ['Eve']]);

    ($this->importCsv)("id,name\n3,Changed\n", ['mode' => 'update'])->assertOk();

    expect(($this->rows)($this->path, 'select name from authors where id = 3'))->toBe([['Changed']]);
});

test('a rejected CSV row imports nothing, even when the table was to be emptied', function () {
    ($this->importCsv)("id,name\n7,Gil\n8,\n", ['empty_table' => true, 'confirmed' => true])->assertStatus(422);

    expect(($this->rows)($this->path, 'select id from authors order by id'))->toBe([[1], [2]]);
});

test('emptying or replacing a table needs confirmation', function () {
    ($this->importCsv)("id,name\n7,Gil\n", ['empty_table' => true])->assertStatus(409);
    ($this->importCsv)("id,name\n7,Gil\n", ['create' => true, 'if_exists' => 'replace'])->assertStatus(409);
});

test('a CSV creates a typed table and can replace it', function () {
    $options = [
        'table' => 'people', 'create' => true, 'add_id' => true, 'null_as' => 'null',
        'columns' => [
            ['index' => 0, 'name' => 'name', 'type' => 'text'],
            ['index' => 1, 'name' => 'age', 'type' => 'integer'],
            ['index' => 2, 'name' => 'zip', 'type' => 'text'],
        ],
    ];

    ($this->importCsv)("name,age,zip\nAl,30,00501\n\"NULL\",,NULL\n", $options)->assertOk();

    expect(($this->rows)($this->path, 'select id, name, age, zip from people order by id'))
        ->toBe([[1, 'Al', 30, '00501'], [2, 'NULL', null, null]]);

    ($this->importCsv)("name,age,zip\nBo,1,2\n", $options)->assertStatus(422);
    ($this->importCsv)("name,age,zip\nBo,1,2\n", [...$options, 'if_exists' => 'replace', 'confirmed' => true])->assertOk();

    expect(($this->rows)($this->path, 'select name from people'))->toBe([['Bo']]);
});

test('CSV import rejects bad names, unknown columns and uneven rows', function (string $csv, array $options) {
    ($this->importCsv)($csv, $options)->assertStatus(422);
})->with([
    'bad table name' => ["a,b\n1,2\n", ['create' => true, 'table' => 'x; drop table authors']],
    'unknown table' => ["a,b\n1,2\n", ['table' => 'sqlite_master']],
    'unknown column' => ["a,b\n1,2\n", ['columns' => [['index' => 0, 'name' => 'nope']]]],
    'uneven rows' => ["id,name\n9,a\n10\n", []],
]);

test('the CSV preview detects the delimiter and suggests types', function () {
    $this->actingAs($this->user)
        ->post(route('connections.import.csv.preview', $this->connection), [
            'file' => ($this->file)("n;price;code\n1;2.50;007\n2;3;x\n"), 'header' => true, 'encoding' => 'utf-8',
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('delimiter', 'semicolon')
        ->assertJsonPath('total', 2)
        ->assertJsonPath('columns.0.type', 'integer')
        ->assertJsonPath('columns.1.type', 'decimal')
        ->assertJsonPath('columns.2.type', 'text');
});

test('other users cannot export or import', function (string $route) {
    $this->actingAs(User::factory()->create())
        ->postJson(route($route, $this->connection))
        ->assertForbidden();
})->with([
    'connections.export.sql',
    'connections.export.csv',
    'connections.import.csv',
    'connections.import.csv.preview',
    'connections.import.sql',
]);
