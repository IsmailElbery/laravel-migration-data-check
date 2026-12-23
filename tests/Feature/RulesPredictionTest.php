<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Prediction versus reality for the v0.2 rules: every scenario is checked,
 * then the migration really runs on MySQL in strict mode. A CONFLICT must
 * fail with the expected error; anything else must succeed.
 */
final class RulesPredictionTest extends TestCase
{
    private const TABLES = 'posts, categories, teams, codes, items, people, prices';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        if (self::mysqlConfigured() && isset($this->app)) {
            $this->dropTables();
        }

        parent::tearDown();
    }

    private function dropTables(): void
    {
        $this->fixture()->unprepared('SET FOREIGN_KEY_CHECKS = 0; DROP TABLE IF EXISTS '.self::TABLES.'; SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string, 2: string, 3: list<string>, 4: ?int}>
     *                                                                                              setup SQL, table, statements, expected findings ("CODE STATUS reason"), MySQL error or null
     */
    public static function scenarios(): iterable
    {
        $items = 'CREATE TABLE items (id INT PRIMARY KEY, email VARCHAR(100) NULL, team_id INT NULL, n INT NULL, status VARCHAR(20) NULL, code VARCHAR(20) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
        $teams = 'CREATE TABLE teams (id BIGINT UNSIGNED PRIMARY KEY, code INT NULL, KEY (code)) ENGINE=InnoDB';
        $posts = 'CREATE TABLE posts (id INT PRIMARY KEY, team_id BIGINT UNSIGNED NULL, team_int INT NULL, team_code INT NULL) ENGINE=InnoDB';

        // DC001 / DC002: composite unique and primary keys
        yield 'composite unique with duplicates' => [[$items, "INSERT INTO items (id, email, team_id) VALUES (1, 'a', 1), (2, 'A', 1)"], 'items', "\$table->unique(['email', 'team_id']);", ['DC001 CONFLICT'], 1062];
        yield 'composite unique where only NULL rows repeat' => [[$items, "INSERT INTO items (id, email, team_id) VALUES (1, 'a', 1), (2, 'a', NULL), (3, 'a', NULL)"], 'items', "\$table->unique(['email', 'team_id']);", [], null];
        yield 'primary key with duplicates' => [['CREATE TABLE codes (code VARCHAR(20) NOT NULL) ENGINE=InnoDB', "INSERT INTO codes VALUES ('x'), ('x')"], 'codes', "\$table->primary('code');", ['DC001 CONFLICT'], 1062];
        yield 'primary key over NULLs' => [['CREATE TABLE codes (code VARCHAR(20) NULL) ENGINE=InnoDB', "INSERT INTO codes VALUES ('x'), (NULL)"], 'codes', "\$table->primary('code');", ['DC002 CONFLICT'], 1138];
        yield 'primary key on a table that has one' => [[$items], 'items', "\$table->primary('email');", ['DC011 REVIEW primary_key_exists'], 1068];

        // DC006 / DC004: integer changes
        yield 'shrinking an int below its values' => [[$items, 'INSERT INTO items (id, n) VALUES (1, 300)'], 'items', "\$table->tinyInteger('n')->nullable()->change();", ['DC006 CONFLICT'], 1264];
        yield 'unsigned over negative values' => [[$items, 'INSERT INTO items (id, n) VALUES (1, -1)'], 'items', "\$table->unsignedInteger('n')->nullable()->change();", ['DC006 CONFLICT'], 1264];
        yield 'shrinking an int whose values fit' => [[$items, 'INSERT INTO items (id, n) VALUES (1, 5), (2, -5)'], 'items', "\$table->tinyInteger('n')->nullable()->change();", [], null];
        yield 'NOT NULL integer over NULLs' => [[$items, 'INSERT INTO items (id, n) VALUES (1, NULL)'], 'items', "\$table->integer('n')->change();", ['DC002 CONFLICT'], 1138];
        yield 'change drops unsigned' => [[$teams, 'INSERT INTO teams (id) VALUES (1)'], 'teams', "\$table->bigInteger('id')->change();", ['DC004 REVIEW'], null];
        yield 'change drops auto_increment' => [['CREATE TABLE codes (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB', 'INSERT INTO codes VALUES (1)'], 'codes', "\$table->unsignedBigInteger('id')->change();", ['DC004 REVIEW'], null];

        // DC009: decimal changes
        $prices = fn (string $type, string $values) => ['CREATE TABLE prices (id INT AUTO_INCREMENT PRIMARY KEY, amount '.$type.' NULL) ENGINE=InnoDB', "INSERT INTO prices (amount) VALUES {$values}"];
        yield 'fewer integer digits than the values need' => [$prices('DECIMAL(10,2)', '(1234567.89), (1.5)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", ['DC009 CONFLICT'], 1264];
        yield 'rounding that crosses the decimal limit' => [$prices('DECIMAL(10,3)', '(999999.995)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", ['DC009 CONFLICT'], 1264];
        yield 'fewer decimal places' => [$prices('DECIMAL(10,3)', '(1.255), (-1.255), (NULL)'), 'prices', "\$table->decimal('amount', 10, 2)->nullable()->change();", ['DC009 REVIEW rounded'], null];
        yield 'smaller decimal whose values fit' => [$prices('DECIMAL(10,2)', '(123456.78), (-123456.78)'), 'prices', "\$table->decimal('amount', 8, 2)->nullable()->change();", [], null];
        yield 'decimal with Laravel defaults (8, 2)' => [$prices('DECIMAL(12,2)', '(1234567.00)'), 'prices', "\$table->decimal('amount')->nullable()->change();", ['DC009 CONFLICT'], 1264];
        yield 'change drops unsigned on a decimal' => [$prices('DECIMAL(10,2) UNSIGNED', '(5)'), 'prices', "\$table->decimal('amount', 10, 2)->nullable()->change();", ['DC004 REVIEW'], null];

        // DC007: enum changes
        yield 'enum without an existing value' => [[$items, "INSERT INTO items (id, status) VALUES (1, 'active'), (2, 'gone')"], 'items', "\$table->enum('status', ['active', 'inactive'])->nullable()->change();", ['DC007 CONFLICT'], 1265];
        yield 'enum that rewrites case and spaces' => [[$items, "INSERT INTO items (id, status) VALUES (1, 'Active'), (2, 'active ')"], 'items', "\$table->enum('status', ['active', 'inactive'])->nullable()->change();", ['DC007 REVIEW value_normalized'], null];
        yield 'enum with exact values' => [[$items, "INSERT INTO items (id, status) VALUES (1, 'active'), (2, NULL)"], 'items', "\$table->enum('status', ['active', 'inactive'])->nullable()->change();", [], null];

        // DC005: foreign keys
        yield 'foreign key with orphans' => [[$teams, $posts, 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO posts (id, team_id) VALUES (1, 1), (2, 99), (3, NULL)'], 'posts', "\$table->foreign('team_id')->references('id')->on('teams');", ['DC005 CONFLICT orphans'], 1452];
        yield 'foreign key between incompatible types' => [[$teams, $posts], 'posts', "\$table->foreign('team_int')->references('id')->on('teams');", ['DC005 CONFLICT incompatible_types'], 3780];
        yield 'foreign key to a non-unique column' => [[$teams, $posts], 'posts', "\$table->foreign('team_code')->references('code')->on('teams');", ['DC005 CONFLICT parent_not_unique'], 6125];
        yield 'clean foreign key' => [[$teams, $posts, 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO posts (id, team_id) VALUES (1, 1), (2, NULL)'], 'posts', "\$table->foreign('team_id')->references('id')->on('teams')->cascadeOnDelete();", [], null];
        yield 'self-referencing foreign key with orphans' => [['CREATE TABLE categories (id BIGINT UNSIGNED PRIMARY KEY, parent_id BIGINT UNSIGNED NULL) ENGINE=InnoDB', 'INSERT INTO categories VALUES (1, NULL), (2, 1), (3, 42)'], 'categories', "\$table->foreign('parent_id')->references('id')->on('categories');", ['DC005 CONFLICT orphans'], 1452];

        // DC008: new columns on existing rows
        yield 'new NOT NULL date' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->date('born_on');", ['DC008 CONFLICT invalid_implicit_value'], 1292];
        yield 'new NOT NULL unique string' => [[$items, 'INSERT INTO items (id) VALUES (1), (2)'], 'items', "\$table->string('slug')->unique();", ['DC008 CONFLICT duplicate_fill'], 1062];
        yield 'new unique string with a default' => [[$items, 'INSERT INTO items (id) VALUES (1), (2)'], 'items', "\$table->string('slug')->default('x')->unique();", ['DC008 CONFLICT duplicate_fill'], 1062];
        yield 'new constrained foreignId' => [[$teams, 'CREATE TABLE people (id INT PRIMARY KEY) ENGINE=InnoDB', 'INSERT INTO teams (id) VALUES (1)', 'INSERT INTO people VALUES (1)'], 'people', "\$table->foreignId('team_id')->constrained();", ['DC008 CONFLICT missing_parent_key'], 1452];
        yield 'new NOT NULL string' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->string('slug');", ['DC008 REVIEW implicit_default'], null];
        yield 'new NOT NULL timestamp' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->timestamp('seen_at');", ['DC008 REVIEW zero_timestamp'], null];
        yield 'new nullable columns' => [[$items, 'INSERT INTO items (id) VALUES (1), (2)'], 'items', "\$table->string('slug')->nullable()->unique(); \$table->timestamps();", [], null];
        yield 'new NOT NULL unique string on an empty table' => [[$items], 'items', "\$table->string('slug')->unique();", [], null];
        yield 'new nullable constrained foreignId' => [[$teams, 'CREATE TABLE people (id INT PRIMARY KEY) ENGINE=InnoDB', 'INSERT INTO people VALUES (1)'], 'people', "\$table->foreignId('team_id')->nullable()->constrained();", [], null];
        yield 'new unique column with a default and one row' => [[$items, 'INSERT INTO items (id) VALUES (1)'], 'items', "\$table->string('slug')->default('x')->unique();", [], null];
    }

    public function test_no_stored_value_reaches_any_output(): void
    {
        $this->fixture()->unprepared('CREATE TABLE teams (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $this->fixture()->unprepared('CREATE TABLE posts (id INT PRIMARY KEY, team_id BIGINT UNSIGNED NULL, status VARCHAR(40) NULL, n INT NULL) ENGINE=InnoDB');
        $this->fixture()->unprepared("INSERT INTO posts VALUES (1, 987654321, 'secret-status-value', 1234567)");
        $this->installMigration('leak.php', <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::table('posts', function (Blueprint $table) {
                    $table->foreign('team_id')->references('id')->on('teams');
                    $table->enum('status', ['active'])->nullable()->change();
                    $table->tinyInteger('n')->nullable()->change();
                    $table->date('born_on');
                });
            }
        };
        PHP);

        foreach (['json', 'text', 'github'] as $format) {
            $output = new CapturedOutput;
            $exit = Artisan::call('migration:data-check', ['--file' => 'leak.php', '--connection' => 'preflight', '--format' => $format], $output);

            self::assertSame(1, $exit);
            foreach (['987654321', 'secret-status-value', '1234567'] as $value) {
                self::assertStringNotContainsString($value, $output->stdout().$output->stderr(), $format);
            }
        }
    }

    /**
     * @param  list<string>  $setup
     * @param  list<string>  $expected
     */
    #[DataProvider('scenarios')]
    public function test_prediction_matches_reality(array $setup, string $table, string $statements, array $expected, ?int $mysqlError): void
    {
        foreach ($setup as $sql) {
            $this->fixture()->unprepared($sql);
        }

        $this->installMigration('scenario.php', <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::table('{$table}', function (Blueprint \$table) {
                    {$statements}
                });
            }
        };
        PHP);

        $output = new CapturedOutput;
        Artisan::call('migration:data-check', ['--file' => 'scenario.php', '--connection' => 'preflight', '--format' => 'json'], $output);
        $report = json_decode($output->stdout(), true, flags: JSON_THROW_ON_ERROR);

        $findings = array_map(fn ($f) => trim($f['code'].' '.$f['status'].' '.($f['reason'] ?? '')), $report['findings']);
        $findings = array_values(array_filter($findings, fn ($f) => ! str_starts_with($f, 'DC004') || $expected === [] || in_array('DC004 REVIEW', $expected, true)));

        self::assertSame([], $report['errors'], 'the check itself must not fail');
        self::assertSame($expected, $findings);
        self::assertSame($expected === [] ? 'PASS' : null, $expected === [] ? $report['status'] : null);

        try {
            (require $this->migrationsPath.'/migrations/scenario.php')->up();
            $actual = null;
        } catch (QueryException $e) {
            $actual = (int) $e->errorInfo[1];
        }

        self::assertSame($mysqlError, $actual, $mysqlError === null ? 'the migration was predicted to succeed' : 'the migration was predicted to fail');
    }
}
