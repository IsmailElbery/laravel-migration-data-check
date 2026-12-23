<?php

namespace IsmailElbery\MigrationDataCheck\Tests;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use IsmailElbery\MigrationDataCheck\DataCheckServiceProvider;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Integration tests against a real PostgreSQL server, skipped unless
 * MDC_PG_HOST is set. CI sets it.
 *
 * Connections:
 *   fixture   - superuser: creates tables and writes rows
 *   preflight - inspector role: pg_read_all_data only
 *   pgsql     - the migration connection (the application default)
 *
 * Each test starts from an empty public schema.
 */
abstract class PostgresTestCase extends Orchestra
{
    public const INSPECTOR_USER = 'mdc_inspector';

    public const INSPECTOR_PASSWORD = 'mdc-inspector-test-only';

    private static bool $inspectorReady = false;

    protected string $migrationsPath;

    public static function postgresConfigured(): bool
    {
        return getenv('MDC_PG_HOST') !== false;
    }

    protected function getPackageProviders($app): array
    {
        return [DataCheckServiceProvider::class];
    }

    /** @return array<string, mixed> */
    protected static function pgsqlConnection(string $username, string $password): array
    {
        return [
            'driver' => 'pgsql',
            'host' => getenv('MDC_PG_HOST') ?: '127.0.0.1',
            'port' => getenv('MDC_PG_PORT') ?: '5432',
            'database' => getenv('MDC_PG_DATABASE') ?: 'mdc_test',
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
    }

    protected function defineEnvironment($app): void
    {
        $root = [getenv('MDC_PG_USERNAME') ?: 'postgres', getenv('MDC_PG_PASSWORD') ?: ''];

        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', self::pgsqlConnection(...$root));
        $app['config']->set('database.connections.fixture', self::pgsqlConnection(...$root));
        $app['config']->set('database.connections.preflight', self::pgsqlConnection(self::INSPECTOR_USER, self::INSPECTOR_PASSWORD));
        $app['config']->set('database.migrations', 'migrations');

        $this->migrationsPath = sys_get_temp_dir().'/mdc-pg-migrations-'.getmypid();
        @mkdir($this->migrationsPath.'/migrations', 0777, true);
        $app->useDatabasePath($this->migrationsPath);
    }

    protected function setUp(): void
    {
        if (! self::postgresConfigured()) {
            self::markTestSkipped('Set MDC_PG_HOST to run the PostgreSQL integration tests.');
        }

        parent::setUp();

        if (! self::$inspectorReady) {
            $user = self::INSPECTOR_USER;
            $this->fixture()->unprepared("DO \$\$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$user}') THEN
                    CREATE ROLE {$user} LOGIN PASSWORD '".self::INSPECTOR_PASSWORD."';
                END IF;
            END \$\$");
            $this->fixture()->unprepared("GRANT pg_read_all_data TO {$user}");
            self::$inspectorReady = true;
        }

        $this->resetSchema();
        foreach (glob($this->migrationsPath.'/migrations/*.php') as $file) {
            unlink($file);
        }
    }

    protected function tearDown(): void
    {
        if (self::postgresConfigured() && isset($this->app)) {
            DB::purge('preflight');
            $this->resetSchema();
        }

        parent::tearDown();
    }

    private function resetSchema(): void
    {
        $this->fixture()->unprepared('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
    }

    protected function fixture(): Connection
    {
        return DB::connection('fixture');
    }

    protected function installMigration(string $name, string $source): string
    {
        file_put_contents($this->migrationsPath.'/migrations/'.$name, $source);

        return $name;
    }

    /** A migration whose up() runs the given statements inside Schema::table(). */
    protected function tableMigration(string $name, string $table, string $statements): string
    {
        return $this->migrationWithUp($name, "Schema::table('{$table}', function (Blueprint \$table) { {$statements} });");
    }

    protected function migrationWithUp(string $name, string $up): string
    {
        return $this->installMigration($name, <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\DB;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            public function up(): void
            {
                {$up}
            }
        };
        PHP);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{exit: int, stdout: string, stderr: string}
     */
    protected function runCheck(array $options): array
    {
        $output = new CapturedOutput;
        $exit = Artisan::call('migration:data-check', $options + ['--connection' => 'preflight'], $output);

        return ['exit' => $exit, 'stdout' => $output->stdout(), 'stderr' => $output->stderr()];
    }

    /** @return array<string, mixed> */
    protected function report(array $options): array
    {
        return json_decode($this->runCheck($options + ['--format' => 'json'])['stdout'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> "CODE STATUS reason" */
    protected static function findingCodes(array $findings): array
    {
        return array_map(fn ($f) => trim($f['code'].' '.$f['status'].' '.($f['reason'] ?? '')), $findings);
    }
}
