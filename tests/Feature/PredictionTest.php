<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;

/**
 * Prediction versus reality: run the check, then really run the migration on
 * the disposable test database and compare.
 */
final class PredictionTest extends TestCase
{
    /** @return array<string, mixed> */
    private function check(string $file): array
    {
        $output = new CapturedOutput;
        Artisan::call('migration:data-check', ['--file' => $file, '--connection' => 'preflight', '--format' => 'json'], $output);

        return json_decode($output->stdout(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function install(string $name, string $statement): string
    {
        return $this->installMigration($name, <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::table('users', function (Blueprint \$table) {
                    {$statement}
                });
            }
        };
        PHP);
    }

    /** Run the migration for real, on the migration connection. */
    private function migrate(string $name): ?QueryException
    {
        try {
            (require $this->migrationsPath.'/migrations/'.$name)->up();

            return null;
        } catch (QueryException $e) {
            return $e;
        }
    }

    private function column(string $column): object
    {
        return $this->fixture()->selectOne(
            'SELECT COLUMN_COMMENT AS comment, CHARACTER_MAXIMUM_LENGTH AS length, IS_NULLABLE AS nullable
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['users', $column],
        );
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function conflicts(): iterable
    {
        yield 'DC001 duplicate under the collation' => ["\$table->unique('email');", 'DC001', 1062];
        yield 'DC002 null into NOT NULL' => ["\$table->string('phone', 30)->comment('E.164 without plus sign')->change();", 'DC002', 1138];
        yield 'DC003 value longer than the new length' => ["\$table->string('nickname', 20)->nullable()->change();", 'DC003', 1406];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('conflicts')]
    public function test_every_predicted_conflict_really_fails(string $statement, string $code, int $mysqlError): void
    {
        $this->createUsersFixture();
        $this->install('conflict.php', $statement);

        $report = $this->check('conflict.php');
        self::assertSame('CONFLICT', $report['status']);
        self::assertSame([$code], array_column($report['findings'], 'code'));

        $failure = $this->migrate('conflict.php');
        self::assertNotNull($failure, 'the migration was predicted to fail');
        self::assertSame($mysqlError, $failure->errorInfo[1]);
    }

    public function test_a_pass_really_succeeds(): void
    {
        $this->createUsersFixture();
        $this->fixture()->update("UPDATE users SET email = 'other@example.test', phone = '222', nickname = 'short-two' WHERE id = 2");
        $this->install('pass.php', "\$table->unique('email'); \$table->string('phone', 30)->comment('E.164 without plus sign')->change(); \$table->string('nickname', 20)->nullable()->change();");

        self::assertSame('PASS', $this->check('pass.php')['status']);
        self::assertNull($this->migrate('pass.php'));
        self::assertSame('E.164 without plus sign', $this->column('phone')->comment);
    }

    public function test_the_predicted_dropped_comment_is_really_dropped(): void
    {
        $this->createUsersFixture();
        $this->fixture()->update("UPDATE users SET phone = '222' WHERE id = 2");
        $this->install('drop.php', "\$table->string('phone', 30)->change();");

        $report = $this->check('drop.php');
        self::assertSame('REVIEW', $report['status']);
        self::assertSame(['comment'], $report['findings'][0]['attributes']);

        self::assertNull($this->migrate('drop.php'), 'DC004 is a REVIEW: the migration succeeds');
        self::assertSame('', $this->column('phone')->comment);
        self::assertSame('NO', $this->column('phone')->nullable);
    }

    public function test_trailing_spaces_are_a_review_because_mysql_trims_them_silently(): void
    {
        $this->fixture()->unprepared('CREATE TABLE users (id INT PRIMARY KEY, nickname VARCHAR(100) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
        $this->fixture()->insert("INSERT INTO users VALUES (1, 'twenty-characters-ok   ')");
        $this->install('spaces.php', "\$table->string('nickname', 20)->nullable()->change();");

        $report = $this->check('spaces.php');
        self::assertSame('REVIEW', $report['status']);
        self::assertSame('trailing_spaces', $report['findings'][0]['reason']);

        self::assertNull($this->migrate('spaces.php'), 'strict mode does not reject trimmed trailing spaces');
        self::assertSame(20, (int) $this->fixture()->selectOne('SELECT CHAR_LENGTH(nickname) AS n FROM users')->n);
    }
}
