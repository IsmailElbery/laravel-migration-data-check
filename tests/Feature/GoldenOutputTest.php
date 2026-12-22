<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Freezes the exact output of every v0.1 scenario, so refactors cannot
 * change a report by accident. Only the elapsed time and the server version
 * are normalized.
 *
 * To accept an intended change: MDC_UPDATE_GOLDEN=1 vendor/bin/phpunit --filter GoldenOutputTest
 * and review the diff of tests/Fixtures/golden.
 */
final class GoldenOutputTest extends TestCase
{
    private const FIXTURE = '2026_01_01_000001_constrain_users.php';

    /** @return iterable<string, array{string, string}> */
    public static function scenarios(): iterable
    {
        foreach (['conflict', 'pass', 'review', 'applied', 'non_strict', 'connection_override', 'charset_conversion', 'drops_charset', 'myisam', 'raw_statement', 'missing_column', 'file_not_found'] as $scenario) {
            foreach (['json', 'text', 'github'] as $format) {
                yield "{$scenario} {$format}" => [$scenario, $format];
            }
        }
    }

    #[DataProvider('scenarios')]
    public function test_output_is_unchanged(string $scenario, string $format): void
    {
        $file = $this->arrange($scenario);

        $output = new CapturedOutput;
        $exit = Artisan::call('migration:data-check', ['--file' => $file, '--connection' => 'preflight', '--format' => $format], $output);

        $actual = "exit {$exit}\n--- stdout\n".self::normalize($output->stdout())."--- stderr\n".self::normalize($output->stderr());
        $path = __DIR__.'/../Fixtures/golden/'.$scenario.'.'.$format.'.txt';

        if (getenv('MDC_UPDATE_GOLDEN') === '1') {
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $actual);
            self::markTestSkipped('golden file written');
        }

        self::assertFileExists($path, 'run with MDC_UPDATE_GOLDEN=1 to create it');
        self::assertSame(file_get_contents($path), $actual);
    }

    private static function normalize(string $output): string
    {
        $output = preg_replace('/("elapsed_ms": )[0-9.]+/', '${1}0.0', $output);
        $output = preg_replace('/· [0-9.]+ ms/', '· 0.0 ms', $output);

        return preg_replace('/("mysql_version": )"[^"]+"/', '${1}"8.x"', $output);
    }

    private function migration(string $body, string $class = ''): string
    {
        return <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            {$class}
            public function up(): void
            {
                Schema::table('users', function (Blueprint \$table) {
                    {$body}
                });
            }
        };
        PHP;
    }

    private function arrange(string $scenario): string
    {
        $correct = "UPDATE users SET email = 'other@example.test', phone = '222', nickname = 'short-two' WHERE id = 2";

        switch ($scenario) {
            case 'conflict':
                $this->createUsersFixture();

                return $this->installMigration(self::FIXTURE);

            case 'pass':
                $this->createUsersFixture();
                $this->fixture()->update($correct);

                return $this->installMigration('pass.php', $this->migration("\$table->unique('email'); \$table->string('phone', 30)->comment('E.164 without plus sign')->change(); \$table->string('nickname', 20)->nullable()->change();"));

            case 'review':
                $this->createUsersFixture();
                $this->fixture()->update($correct);

                return $this->installMigration('review.php', $this->migration("\$table->string('phone', 30)->change();"));

            case 'applied':
                $this->createUsersFixture();
                $this->fixture()->unprepared('CREATE TABLE migrations (id INT AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255), batch INT)');
                $this->fixture()->insert("INSERT INTO migrations (migration, batch) VALUES ('2026_01_01_000001_constrain_users', 1)");

                return $this->installMigration(self::FIXTURE);

            case 'non_strict':
                config()->set('database.connections.mysql.strict', false);
                $this->createUsersFixture();

                return $this->installMigration(self::FIXTURE);

            case 'connection_override':
                $this->createUsersFixture();

                return $this->installMigration('other.php', $this->migration("\$table->unique('email');", "protected \$connection = 'reporting';"));

            case 'charset_conversion':
                $this->createUsersFixture();

                return $this->installMigration('charset.php', $this->migration("\$table->string('nickname', 100)->nullable()->charset('latin1')->change();"));

            case 'drops_charset':
                $this->fixture()->unprepared('CREATE TABLE users (id INT PRIMARY KEY, nickname VARCHAR(100) CHARACTER SET latin1 NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

                return $this->installMigration('drops.php', $this->migration("\$table->string('nickname', 100)->nullable()->change();"));

            case 'myisam':
                $this->fixture()->unprepared('CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(191)) ENGINE=MyISAM');

                return $this->installMigration('myisam.php', $this->migration("\$table->unique('email');"));

            case 'raw_statement':
                $this->createUsersFixture();

                return $this->installMigration('raw.php', str_replace(
                    "Schema::table('users'",
                    "DB::table('users')->whereNull('phone')->update(['phone' => '0']);\n        Schema::table('users'",
                    $this->migration("\$table->string('phone', 30)->change();"),
                ));

            case 'missing_column':
                $this->createUsersFixture();

                return $this->installMigration('missing.php', $this->migration("\$table->unique('username'); \$table->unique('email');"));

            case 'file_not_found':
                return 'nope.php';
        }

        throw new \LogicException($scenario);
    }
}
