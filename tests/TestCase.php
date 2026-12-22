<?php

namespace IsmailElbery\MigrationDataCheck\Tests;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use IsmailElbery\MigrationDataCheck\DataCheckServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Integration tests run against a real MySQL server. They are skipped unless
 * MDC_MYSQL_HOST is set; CI always sets it and fails on skipped tests.
 *
 * Connections:
 *   fixture   - privileged account: creates tables and writes rows
 *   preflight - inspector account: SELECT only
 *   mysql     - the migration connection (the application default)
 *
 * No RefreshDatabase or DatabaseTransactions: the inspector needs its own
 * session and sees only committed data.
 */
abstract class TestCase extends Orchestra
{
    public const INSPECTOR_USER = 'mdc_inspector';

    public const INSPECTOR_PASSWORD = 'mdc-inspector-test-only';

    private static bool $inspectorReady = false;

    protected string $migrationsPath;

    public static function mysqlConfigured(): bool
    {
        return getenv('MDC_MYSQL_HOST') !== false;
    }

    protected function getPackageProviders($app): array
    {
        return [DataCheckServiceProvider::class];
    }

    /** @return array<string, mixed> */
    protected static function mysqlConnection(string $username, string $password, array $overrides = []): array
    {
        return array_merge([
            'driver' => 'mysql',
            'host' => getenv('MDC_MYSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('MDC_MYSQL_PORT') ?: '3306',
            'database' => getenv('MDC_MYSQL_DATABASE') ?: 'mdc_test',
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ], $overrides);
    }

    protected function defineEnvironment($app): void
    {
        $root = [getenv('MDC_MYSQL_USERNAME') ?: 'root', getenv('MDC_MYSQL_PASSWORD') ?: ''];

        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql', self::mysqlConnection(...$root));
        $app['config']->set('database.connections.fixture', self::mysqlConnection(...$root));
        $app['config']->set('database.connections.preflight', self::mysqlConnection(self::INSPECTOR_USER, self::INSPECTOR_PASSWORD));
        $app['config']->set('database.migrations', 'migrations');

        $this->migrationsPath = sys_get_temp_dir().'/mdc-migrations-'.getmypid();
        @mkdir($this->migrationsPath.'/migrations', 0777, true);
        $app->useDatabasePath($this->migrationsPath);
    }

    protected function setUp(): void
    {
        if (! self::mysqlConfigured()) {
            self::markTestSkipped('Set MDC_MYSQL_HOST to run the MySQL integration tests.');
        }

        parent::setUp();

        if (! self::$inspectorReady) {
            $db = getenv('MDC_MYSQL_DATABASE') ?: 'mdc_test';
            $user = "'".self::INSPECTOR_USER."'@'%'";
            $this->fixture()->unprepared("CREATE USER IF NOT EXISTS {$user} IDENTIFIED BY '".self::INSPECTOR_PASSWORD."'");
            $this->fixture()->unprepared("GRANT SELECT ON `{$db}`.* TO {$user}");
            self::$inspectorReady = true;
        }

        $this->fixture()->unprepared('DROP TABLE IF EXISTS users, migrations');
        foreach (glob($this->migrationsPath.'/migrations/*.php') as $file) {
            unlink($file);
        }
    }

    protected function tearDown(): void
    {
        if (self::mysqlConfigured() && isset($this->app)) {
            DB::purge('preflight');
        }

        parent::tearDown();
    }

    protected function fixture(): Connection
    {
        return DB::connection('fixture');
    }

    /** The users table from the guide, with the four synthetic rows. */
    protected function createUsersFixture(): void
    {
        $this->fixture()->unprepared(file_get_contents(__DIR__.'/Fixtures/users.sql'));
    }

    /** Copy a migration from tests/Fixtures/migrations into the app's migrations folder. */
    protected function installMigration(string $name, ?string $source = null): string
    {
        $target = $this->migrationsPath.'/migrations/'.$name;
        file_put_contents($target, $source ?? file_get_contents(__DIR__.'/Fixtures/migrations/'.$name));

        return $name;
    }
}
