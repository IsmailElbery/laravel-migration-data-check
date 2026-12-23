<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use IsmailElbery\MigrationDataCheck\Dialect\MySql\MySqlDialect;
use IsmailElbery\MigrationDataCheck\Drift\Comparator;
use IsmailElbery\MigrationDataCheck\Drift\Schema;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\Support\DriftScenario;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;

/**
 * The MySQL catalog reader for migration:drift: two databases built by the
 * same Laravel code must compare equal; manual changes must show up exactly.
 * Then the migration:drift command on top of it.
 */
final class DriftSchemaTest extends TestCase
{
    private const DATABASES = ['mdc_drift_actual', 'mdc_drift_expected'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $root = [getenv('MDC_MYSQL_USERNAME') ?: 'root', getenv('MDC_MYSQL_PASSWORD') ?: ''];
        foreach (self::DATABASES as $database) {
            $app['config']->set("database.connections.{$database}", self::mysqlConnection(...$root, ...[['database' => $database]]));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::DATABASES as $database) {
            $this->fixture()->unprepared("DROP DATABASE IF EXISTS {$database}; CREATE DATABASE {$database}");
            DB::purge($database);
            DriftScenario::build(DB::connection($database));
        }
    }

    protected function tearDown(): void
    {
        if (self::mysqlConfigured() && isset($this->app)) {
            foreach (self::DATABASES as $database) {
                DB::purge($database);
                $this->fixture()->unprepared("DROP DATABASE IF EXISTS {$database}");
            }
        }

        parent::tearDown();
    }

    private function schema(string $database): Schema
    {
        return (new MySqlDialect)->metadata(DB::connection($database))->schema();
    }

    public function test_the_same_migrations_give_no_drift(): void
    {
        $actual = $this->schema('mdc_drift_actual');

        self::assertSame([], (new Comparator)->compare($actual, $this->schema('mdc_drift_expected')));
        self::assertSame(['teams', 'users'], array_keys($actual->tables));
        self::assertSame(['id', 'email', 'phone', 'balance', 'team_id', 'active', 'created_at', 'updated_at'], array_keys($actual->tables['users']->columns));
        self::assertCount(4, $actual->tables['users']->indexes, 'PRIMARY, email unique, phone index, team_id foreign key index');
        self::assertSame('cascade', $actual->tables['users']->foreignKeys[0]->onDelete);
    }

    public function test_manual_changes_are_reported(): void
    {
        DB::connection('mdc_drift_actual')->unprepared(implode('; ', [
            'CREATE TABLE audit_logs (id INT PRIMARY KEY) ENGINE=InnoDB',
            'ALTER TABLE users ADD COLUMN legacy_code VARCHAR(40) NULL',
            'ALTER TABLE users MODIFY phone VARCHAR(30) NULL',
            'ALTER TABLE users ALTER balance DROP DEFAULT',
            'ALTER TABLE users DROP INDEX users_phone_index',
            'ALTER TABLE users RENAME INDEX users_email_unique TO my_email_key',
            'ALTER TABLE users DROP FOREIGN KEY users_team_id_foreign',
            'ALTER TABLE users ADD CONSTRAINT users_team_id_foreign FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE RESTRICT',
            'ALTER TABLE teams COLLATE utf8mb4_bin',
        ]));

        $differences = (new Comparator)->compare($this->schema('mdc_drift_actual'), $this->schema('mdc_drift_expected'));

        self::assertSame([
            'extra table audit_logs',
            'different table teams collation',
            'different column users.balance default',
            'extra column users.legacy_code',
            'different column users.phone type',
            'missing index users.users_phone_index',
            'different foreign_key users.users_team_id_foreign on_delete',
        ], DriftScenario::summary($differences), 'the renamed unique index is not drift');
    }

    /** @return array{exit: int, stdout: string, stderr: string} */
    private function drift(array $options = [], string $format = 'json'): array
    {
        $output = new CapturedOutput;
        $exit = Artisan::call('migration:drift', array_merge(
            ['--connection' => 'mdc_drift_actual', '--against' => 'mdc_drift_expected', '--format' => $format], $options,
        ), $output);

        return ['exit' => $exit, 'stdout' => $output->stdout(), 'stderr' => $output->stderr()];
    }

    private function recordMigrations(string $database, array $names): void
    {
        $db = DB::connection($database);
        $db->getSchemaBuilder()->create('migrations', function ($table) {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });
        foreach ($names as $name) {
            $db->table('migrations')->insert(['migration' => $name, 'batch' => 1]);
        }
    }

    private function addDrift(): void
    {
        DB::connection('mdc_drift_actual')->unprepared(implode('; ', [
            'CREATE TABLE audit_logs (id INT PRIMARY KEY)',
            'CREATE TABLE telescope_entries (id INT PRIMARY KEY)',
            "ALTER TABLE users ADD COLUMN legacy_code VARCHAR(40) NULL DEFAULT 'top-secret-default' COMMENT 'secret-comment'",
            'ALTER TABLE users MODIFY phone VARCHAR(30) NULL',
            // A new default value is not drift: only presence is compared.
            'ALTER TABLE users ALTER balance SET DEFAULT 12345.67',
            'ALTER TABLE users ALTER active DROP DEFAULT',
            'ALTER TABLE users DROP INDEX users_phone_index',
        ]));
    }

    public function test_the_command_passes_when_the_schemas_match(): void
    {
        $this->recordMigrations('mdc_drift_actual', ['2024_01_01_000000_create_users']);
        $this->recordMigrations('mdc_drift_expected', ['2024_01_01_000000_create_users']);

        $r = $this->drift(format: 'text');

        self::assertSame(0, $r['exit'], $r['stdout']);
        self::assertStringContainsString('Schema drift: mdc_drift_actual vs. mdc_drift_expected (migrations)', $r['stdout']);
        self::assertStringContainsString('Status: PASS (exit 0) · 2 tables compared · 0 differences', $r['stdout'], 'the migrations table is never compared');
        self::assertStringNotContainsString('Migration history differs', $r['stdout']);
    }

    public function test_the_command_reports_drift_in_every_format(): void
    {
        $this->recordMigrations('mdc_drift_actual', ['2024_01_01_000000_create_users', '2024_06_01_000000_hotfix']);
        $this->recordMigrations('mdc_drift_expected', ['2024_01_01_000000_create_users', '2025_01_01_000000_add_orders']);
        $this->addDrift();

        $json = $this->drift(['--ignore-table' => ['telescope_*']]);
        self::assertSame(1, $json['exit']);
        $report = json_decode($json['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['schema_version' => 1, 'command' => 'drift', 'status' => 'DRIFT', 'exit_code' => 1], array_slice($report, 0, 4));
        self::assertSame(['only_here' => ['2024_06_01_000000_hotfix'], 'only_in_reference' => ['2025_01_01_000000_add_orders']], $report['migrations']);
        self::assertSame(2, $report['tables_compared']);
        self::assertSame(['differences' => 5, 'extra' => 2, 'missing' => 1, 'different' => 2], array_slice($report['summary'], 0, 4));
        self::assertSame([
            'kind' => 'different', 'object' => 'column', 'table' => 'users', 'name' => 'phone', 'attributes' => ['type'],
            'details' => ['type' => ['actual' => 'varchar(30)', 'expected' => 'varchar(20)']],
        ], $report['differences'][3]);
        self::assertSame(['default'], $report['differences'][1]['attributes']);
        self::assertArrayNotHasKey('details', $report['differences'][1], 'a default is reported as differing, never shown');
        self::assertSame('mysql', $report['environment']['driver']);
        self::assertSame('mdc_drift_actual', $report['environment']['connection']['name']);
        self::assertSame('repeatable-read, read-only', $report['environment']['against']['snapshot']);
        self::assertArrayHasKey('mysql_version', $report['environment']['against']);
        self::assertStringContainsString('migration:drift DRIFT (exit 1), 5 differences', $json['stderr']);

        $text = $this->drift(['--ignore-table' => ['telescope_*']], 'text');
        self::assertSame(1, $text['exit']);
        foreach ([
            'Status: DRIFT (exit 1) · 2 tables compared · 5 differences',
            '  EXTRA      table        audit_logs  not created by any migration',
            '  DIFFERENT  column       users.active  default differs',
            '  EXTRA      column       users.legacy_code  varchar(40)',
            '  DIFFERENT  column       users.phone  type varchar(30), expected varchar(20)',
            '  MISSING    index        users (phone)  name users_phone_index',
            'Migration history differs: the differences above may come from these migrations.',
            '  Recorded only in mdc_drift_actual:',
            '    2024_06_01_000000_hotfix',
            'To write migrations for extra tables, see https://github.com/kitloong/laravel-migrations-generator',
        ] as $line) {
            self::assertStringContainsString($line, $text['stdout']);
        }
        self::assertStringNotContainsString('telescope', $text['stdout']);

        $github = $this->drift(['--allow-drift' => true], 'github');
        self::assertSame(0, $github['exit'], '--allow-drift still reports');
        self::assertStringContainsString('::warning title=Schema drift%3A extra table::telescope_entries not created by any migration', $github['stdout']);
        self::assertStringContainsString('::warning title=Schema drift%3A migration history differs::1 recorded only in mdc_drift_actual%2C 1 only in mdc_drift_expected'."\n", str_replace(',', '%2C', $github['stdout']));
        self::assertSame(7, substr_count($github['stdout'], '::warning '));

        foreach ([$json, $text, $github] as $r) {
            foreach (['top-secret-default', 'secret-comment', '12345'] as $secret) {
                self::assertStringNotContainsString($secret, $r['stdout'].$r['stderr']);
            }
        }
    }

    public static function invalidRuns(): iterable
    {
        yield 'same connection' => [['--against' => 'mdc_drift_actual'], 'SAME_CONNECTION'];
        yield 'missing against' => [['--against' => ''], 'INVALID_ARGUMENTS'];
        yield 'unknown connection' => [['--against' => 'nope'], 'CONNECTION_NOT_CONFIGURED'];
        yield 'bad pattern' => [['--ignore-table' => ['users; drop']], 'INVALID_ARGUMENTS'];
        yield 'driver mismatch' => [['--against' => 'pg_reference'], 'DRIVER_MISMATCH'];
        yield 'sqlite' => [['--against' => 'sqlite_reference'], 'UNSUPPORTED_DRIVER'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRuns')]
    public function test_invalid_runs_end_in_error(array $options, string $code): void
    {
        config()->set('database.connections.pg_reference', ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'x']);
        config()->set('database.connections.sqlite_reference', ['driver' => 'sqlite', 'database' => ':memory:']);

        $r = $this->drift($options);

        self::assertSame(3, $r['exit']);
        $report = json_decode($r['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $report['status']);
        self::assertSame($code, $report['errors'][0]['code']);
    }

    public function test_a_failing_connection_is_reported_with_its_side(): void
    {
        config()->set('database.connections.broken', ['password' => 'wrong-password-xyz'] + config('database.connections.mdc_drift_expected'));

        $r = $this->drift(['--against' => 'broken']);

        self::assertSame(3, $r['exit']);
        $report = json_decode($r['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['side' => 'against', 'phase' => 'setup'], array_slice($report['errors'][0], 0, 2));
        self::assertStringNotContainsString('wrong-password-xyz', $r['stdout'].$r['stderr']);
    }

    public function test_generate_writes_a_guarded_migration_that_adopts_the_extra_objects(): void
    {
        DB::connection('mdc_drift_actual')->unprepared(implode('; ', [
            "CREATE TABLE audit_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(50) NOT NULL,
                amount DECIMAL(12,4) NULL,
                payload JSON NULL,
                flagged TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP(3) NULL,
                code CHAR(8) COLLATE utf8mb4_bin NULL,
                UNIQUE KEY audit_logs_action_code_unique (action, code),
                CONSTRAINT audit_logs_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "ALTER TABLE users ADD COLUMN legacy_code VARCHAR(40) NULL DEFAULT 'top-secret-default'",
            'ALTER TABLE users ADD COLUMN manager_id BIGINT UNSIGNED NULL',
            "ALTER TABLE users ADD COLUMN `evil'?>*/name` INT NULL",
            "ALTER TABLE users ADD COLUMN mood ENUM('happy','sad') NULL",
            'ALTER TABLE users ADD COLUMN email_lower VARCHAR(255) AS (LOWER(email)) VIRTUAL',
            'CREATE INDEX users_manager_phone_index ON users (manager_id, phone)',
            'ALTER TABLE users ADD CONSTRAINT users_manager_id_foreign FOREIGN KEY (manager_id) REFERENCES users (id) ON DELETE SET NULL',
            'ALTER TABLE users MODIFY phone VARCHAR(30) NULL',
            'ALTER TABLE users DROP INDEX users_email_unique',
        ]));

        $r = $this->drift(['--generate' => true]);
        self::assertSame(1, $r['exit'], $r['stdout']);
        $report = json_decode($r['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(4, $report['generated']['todos'], 'two defaults, enum, generated column');
        self::assertSame(7, $report['generated']['adopted'], 'table, 3 columns, index, 2 foreign keys');

        $files = glob($this->migrationsPath.'/migrations/*_adopt_schema_drift.php');
        self::assertCount(1, $files);
        self::assertSame('database/migrations/'.basename($files[0]), $report['generated']['file']);
        $source = file_get_contents($files[0]);

        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($files[0]).' 2>&1', $lint, $code);
        self::assertSame(0, $code, implode("\n", $lint));
        self::assertStringNotContainsString('top-secret-default', $source);
        self::assertStringContainsString("\$table->integer('evil\\'?>*/name')->nullable();", $source, 'names are PHP string literals');
        self::assertStringContainsString('// TODO column users.evil\'? >* /name', $source."// TODO column users.evil'? >* /name", 'comments are defused');
        self::assertStringContainsString('// Not adopted: decide by hand which side is right.', $source);
        self::assertStringContainsString('// MISSING index users.users_email_unique', $source);
        self::assertStringContainsString('// DIFFERENT column users.phone: type varchar(30), expected varchar(20)', $source);

        // On a database built from the migrations, it adds the extra objects.
        $before = $this->schema('mdc_drift_actual');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'mdc_drift_expected', '--path' => $files[0], '--realpath' => true, '--force' => true]));

        $left = (new Comparator)->compare($this->schema('mdc_drift_actual'), $this->schema('mdc_drift_expected'), ['migrations']);
        self::assertSame([
            'different column audit_logs.flagged default',
            'extra column users.email_lower',
            'different column users.legacy_code default',
            'extra column users.mood',
            'different column users.phone type',
            'missing index users.users_email_unique',
        ], DriftScenario::summary($left), 'only the TODO items and the decisions are left');

        // On the database it was generated from, it does nothing.
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'mdc_drift_actual', '--path' => $files[0], '--realpath' => true, '--force' => true]));
        self::assertSame([], (new Comparator)->compare($this->schema('mdc_drift_actual'), $before, ['migrations']));
    }

    public function test_generate_never_overwrites_and_skips_when_nothing_is_extra(): void
    {
        $pass = $this->drift(['--generate' => true], 'text');
        self::assertSame(0, $pass['exit']);
        self::assertStringContainsString('Nothing to generate', $pass['stdout']);

        DB::connection('mdc_drift_actual')->unprepared('ALTER TABLE users MODIFY phone VARCHAR(30) NULL');
        $onlyDifferent = $this->drift(['--generate' => true]);
        self::assertNull(json_decode($onlyDifferent['stdout'], true)['generated']['file'], 'a DIFFERENT column alone is a decision, not something to adopt');
        self::assertSame([], glob($this->migrationsPath.'/migrations/*.php'));

        DB::connection('mdc_drift_actual')->unprepared('CREATE TABLE audit_logs (id INT PRIMARY KEY)');
        // A path that cannot be a directory: fails even for root.
        $directory = $this->migrationsPath.'/migrations';
        rename($directory, $directory.'-moved');
        touch($directory);
        try {
            $denied = $this->drift(['--generate' => true]);
        } finally {
            unlink($directory);
            rename($directory.'-moved', $directory);
        }
        self::assertSame(3, $denied['exit']);
        self::assertSame('GENERATE_FAILED', json_decode($denied['stdout'], true)['errors'][0]['code']);
        self::assertSame(2, json_decode($denied['stdout'], true)['summary']['differences'] ?? null, 'the report is kept');
    }
}
