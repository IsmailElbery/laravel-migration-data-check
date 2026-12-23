<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature\Postgres;

use Illuminate\Database\QueryException;
use IsmailElbery\MigrationDataCheck\Tests\PostgresTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Prediction versus reality on PostgreSQL: every scenario is checked, then
 * the migration really runs. A CONFLICT (and the REVIEWs that name a sure
 * failure) must fail with the expected SQLSTATE; anything else must succeed.
 */
final class PostgresPredictionTest extends PostgresTestCase
{
    /**
     * @return iterable<string, array{0: list<string>, 1: string, 2: string, 3: list<string>, 4: ?string}>
     *                                                                       setup SQL, table, statements, expected findings, SQLSTATE or null
     */
    public static function scenarios(): iterable
    {
        $items = 'CREATE TABLE items (id int PRIMARY KEY, email varchar(100) NULL, team_id int NULL, n bigint NULL, status varchar(20) NULL, code varchar(20) NULL)';
        $teams = 'CREATE TABLE teams (id bigint PRIMARY KEY, code int NULL, name varchar(20) NULL)';
        $posts = 'CREATE TABLE posts (id int PRIMARY KEY, team_id bigint NULL, team_int int NULL, team_code int NULL, team_name varchar(20) NULL)';

        // DC001 / DC002: unique and primary keys
        yield 'unique with duplicates' => [[$items, "INSERT INTO items (id, email) VALUES (1, 'a'), (2, 'a')"], 'items', "\$table->unique('email');", ['DC001 CONFLICT'], '23505'];
        yield 'unique where values differ only by case or trailing spaces' => [[$items, "INSERT INTO items (id, email) VALUES (1, 'a'), (2, 'A'), (3, 'a ')"], 'items', "\$table->unique('email');", [], null];
        yield 'composite unique where only NULL rows repeat' => [[$items, "INSERT INTO items (id, email, team_id) VALUES (1, 'a', 1), (2, 'a', NULL), (3, 'a', NULL)"], 'items', "\$table->unique(['email', 'team_id']);", [], null];
        yield 'primary key over NULLs' => [['CREATE TABLE codes (code varchar(20) NULL)', "INSERT INTO codes VALUES ('x'), (NULL)"], 'codes', "\$table->primary('code');", ['DC002 CONFLICT'], '23502'];
        yield 'primary key with duplicates' => [['CREATE TABLE codes (code varchar(20) NOT NULL)', "INSERT INTO codes VALUES ('x'), ('x')"], 'codes', "\$table->primary('code');", ['DC001 CONFLICT'], '23505'];
        yield 'primary key on a table that has one' => [[$items], 'items', "\$table->primary('email');", ['DC011 REVIEW primary_key_exists'], '42P16'];

        // DC003 / DC002 / DC004: string changes
        yield 'shorter varchar with long values' => [[$items, "INSERT INTO items (id, email) VALUES (1, 'abcdefghij')"], 'items', "\$table->string('email', 5)->nullable()->change();", ['DC003 CONFLICT'], '22001'];
        yield 'shorter varchar where only trailing spaces exceed' => [[$items, "INSERT INTO items (id, email) VALUES (1, 'abc       ')"], 'items', "\$table->string('email', 5)->nullable()->change();", ['DC003 REVIEW trailing_spaces'], null];
        yield 'text to a short string with long values' => [['CREATE TABLE notes (id int PRIMARY KEY, body text NULL)', "INSERT INTO notes VALUES (1, 'abcdefghij'), (2, NULL)"], 'notes', "\$table->string('body', 5)->nullable()->change();", ['DC003 CONFLICT'], '22001'];
        yield 'text to a string where only trailing spaces exceed' => [['CREATE TABLE notes (id int PRIMARY KEY, body text NULL)', "INSERT INTO notes VALUES (1, 'abc       ')"], 'notes', "\$table->string('body', 5)->nullable()->change();", ['DC003 REVIEW trailing_spaces'], null];
        yield 'text to a string whose values fit' => [['CREATE TABLE notes (id int PRIMARY KEY, body text NULL)', "INSERT INTO notes VALUES (1, 'abc')"], 'notes', "\$table->string('body', 5)->nullable()->change();", [], null];
        yield 'NOT NULL string over NULLs' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->string('email', 100)->change();", ['DC002 CONFLICT'], '23502'];
        yield 'change drops default, comment and collation' => [["CREATE TABLE items (id int PRIMARY KEY, email varchar(100) COLLATE \"C\" NULL DEFAULT 'x')", "COMMENT ON COLUMN items.email IS 'kept?'", 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->string('email', 150)->nullable()->change();", ['DC004 REVIEW'], null];
        yield 'change drops a serial sequence' => [['CREATE TABLE codes (id bigserial PRIMARY KEY)', 'INSERT INTO codes DEFAULT VALUES'], 'codes', "\$table->bigInteger('id')->change();", ['DC004 REVIEW'], null];

        // DC006: integer changes
        yield 'smaller integer below its values' => [[$items, 'INSERT INTO items (id, n) VALUES (1, 40000)'], 'items', "\$table->smallInteger('n')->nullable()->change();", ['DC006 CONFLICT'], '22003'];
        yield 'tinyInteger is smallint on PostgreSQL' => [[$items, 'INSERT INTO items (id, n) VALUES (1, 300)'], 'items', "\$table->tinyInteger('n')->nullable()->change();", [], null];
        yield 'unsigned is ignored on PostgreSQL' => [[$items, 'INSERT INTO items (id, n) VALUES (1, -1)'], 'items', "\$table->unsignedInteger('n')->nullable()->change();", [], null];

        // DC009: decimal changes
        $prices = fn (string $type, string $values) => ['CREATE TABLE prices (id serial PRIMARY KEY, amount '.$type.' NULL)', "INSERT INTO prices (amount) VALUES {$values}"];
        yield 'fewer integer digits than the values need' => [$prices('numeric(10,2)', '(1234567.89), (1.5)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", ['DC009 CONFLICT'], '22003'];
        yield 'rounding that crosses the decimal limit' => [$prices('numeric(10,3)', '(999999.995)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", ['DC009 CONFLICT'], '22003'];
        yield 'fewer decimal places' => [$prices('numeric(10,3)', '(1.255), (-1.255), (NULL)'), 'prices', "\$table->decimal('amount', 10, 2)->nullable()->change();", ['DC009 REVIEW rounded'], null];
        yield 'smaller decimal whose values fit' => [$prices('numeric(10,2)', '(123456.78), (-123456.78)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", [], null];
        yield 'unbounded numeric to a decimal' => [$prices('numeric', '(12.3456)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", ['DC009 REVIEW rounded'], null];
        yield 'unbounded numeric with a value too large' => [$prices('numeric', '(123456789)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", ['DC009 CONFLICT'], '22003'];

        // DC007: enum changes do not compile on PostgreSQL
        yield 'enum change' => [[$items, "INSERT INTO items (id, status) VALUES (1, 'active')"], 'items', "\$table->enum('status', ['active', 'inactive'])->nullable()->change();", ['DC011 REVIEW enum_not_supported'], '42601'];

        // DC005: foreign keys
        yield 'foreign key with orphans' => [[$teams, $posts, 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO posts (id, team_id) VALUES (1, 1), (2, 99), (3, NULL)'], 'posts', "\$table->foreign('team_id')->references('id')->on('teams');", ['DC005 CONFLICT orphans'], '23503'];
        yield 'foreign key from a string to an integer' => [[$teams, $posts], 'posts', "\$table->foreign('team_name')->references('id')->on('teams');", ['DC005 CONFLICT incompatible_types'], '42804'];
        yield 'foreign key to a non-unique column' => [[$teams, $posts], 'posts', "\$table->foreign('team_code')->references('code')->on('teams');", ['DC005 CONFLICT parent_not_unique'], '42830'];
        yield 'foreign key from int to bigint' => [[$teams, $posts, 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO posts (id, team_int) VALUES (1, 1)'], 'posts', "\$table->foreign('team_int')->references('id')->on('teams');", [], null];
        yield 'clean foreign key' => [[$teams, $posts, 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO posts (id, team_id) VALUES (1, 1), (2, NULL)'], 'posts', "\$table->foreign('team_id')->references('id')->on('teams')->cascadeOnDelete();", [], null];

        // DC008: new columns on existing rows
        yield 'new NOT NULL string' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->string('slug');", ['DC008 CONFLICT null_rows'], '23502'];
        yield 'new NOT NULL date' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->date('born_on');", ['DC008 CONFLICT null_rows'], '23502'];
        yield 'new constrained foreignId' => [[$teams, 'CREATE TABLE people (id int PRIMARY KEY)', 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO people VALUES (1)'], 'people', "\$table->foreignId('team_id')->constrained();", ['DC008 CONFLICT null_rows'], '23502'];
        yield 'new foreignId whose default has no parent' => [[$teams, 'CREATE TABLE people (id int PRIMARY KEY)', 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO people VALUES (1)'], 'people', "\$table->foreignId('team_id')->default(5)->constrained();", ['DC008 CONFLICT missing_parent_key'], '23503'];
        yield 'new unique string with a default' => [[$items, 'INSERT INTO items (id) VALUES (1), (2)'], 'items', "\$table->string('slug')->default('x')->unique();", ['DC008 CONFLICT duplicate_fill'], '23505'];
        yield 'new nullable columns' => [[$items, 'INSERT INTO items (id) VALUES (1), (2)'], 'items', "\$table->string('slug')->nullable()->unique(); \$table->timestamps();", [], null];
        yield 'new NOT NULL string on an empty table' => [[$items], 'items', "\$table->string('slug')->unique();", [], null];
        yield 'new string with a default' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->string('slug')->default('x');", [], null];
    }

    /**
     * @param  list<string>  $setup
     * @param  list<string>  $expected
     */
    #[DataProvider('scenarios')]
    public function test_prediction_matches_reality(array $setup, string $table, string $statements, array $expected, ?string $sqlState): void
    {
        foreach ($setup as $sql) {
            $this->fixture()->unprepared($sql);
        }

        $this->tableMigration('scenario.php', $table, $statements);
        $report = $this->report(['--file' => 'scenario.php']);

        self::assertSame([], $report['errors'], 'the check itself must not fail');
        self::assertSame($expected, self::findingCodes($report['findings']));
        if ($expected === []) {
            self::assertSame(['PASS', 'complete'], [$report['status'], $report['coverage']]);
        }

        try {
            (require $this->migrationsPath.'/migrations/scenario.php')->up();
            $actual = null;
        } catch (QueryException $e) {
            $actual = (string) $e->errorInfo[0];
        }

        self::assertSame($sqlState, $actual, $sqlState === null ? 'the migration was predicted to succeed' : 'the migration was predicted to fail');
    }
}
