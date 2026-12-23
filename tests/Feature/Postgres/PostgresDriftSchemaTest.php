<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature\Postgres;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use IsmailElbery\MigrationDataCheck\Dialect\Postgres\PostgresDialect;
use IsmailElbery\MigrationDataCheck\Drift\Comparator;
use IsmailElbery\MigrationDataCheck\Drift\Schema;
use IsmailElbery\MigrationDataCheck\Tests\PostgresTestCase;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\Support\DriftScenario;

/**
 * The PostgreSQL catalog reader for migration:drift. Each side lives in its
 * own schema; the reader only sees current_schema().
 */
final class PostgresDriftSchemaTest extends PostgresTestCase
{
    private const SCHEMAS = ['drift_actual', 'drift_expected'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $root = [getenv('MDC_PG_USERNAME') ?: 'postgres', getenv('MDC_PG_PASSWORD') ?: ''];
        foreach (self::SCHEMAS as $schema) {
            $app['config']->set("database.connections.{$schema}", ['search_path' => $schema] + self::pgsqlConnection(...$root));
        }
        // The read-only inspector role (pg_read_all_data), looking at drift_actual.
        $app['config']->set('database.connections.drift_preflight', ['search_path' => 'drift_actual'] + self::pgsqlConnection(self::INSPECTOR_USER, self::INSPECTOR_PASSWORD));
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::SCHEMAS as $schema) {
            $this->fixture()->unprepared("DROP SCHEMA IF EXISTS {$schema} CASCADE; CREATE SCHEMA {$schema}");
            DB::purge($schema);
            DriftScenario::build(DB::connection($schema));
        }
    }

    protected function tearDown(): void
    {
        if (self::postgresConfigured() && isset($this->app)) {
            foreach (self::SCHEMAS as $schema) {
                DB::purge($schema);
                $this->fixture()->unprepared("DROP SCHEMA IF EXISTS {$schema} CASCADE");
            }
        }

        parent::tearDown();
    }

    private function schema(string $connection): Schema
    {
        return (new PostgresDialect)->metadata(DB::connection($connection))->schema();
    }

    public function test_the_same_migrations_give_no_drift(): void
    {
        $actual = $this->schema('drift_actual');

        self::assertSame([], (new Comparator)->compare($actual, $this->schema('drift_expected')));
        self::assertSame(['teams', 'users'], array_keys($actual->tables));
        self::assertSame([], $this->schema('pgsql')->tables, 'other schemas are out of scope');

        $users = $actual->tables['users'];
        self::assertTrue($users->columns['id']->autoIncrement);
        self::assertFalse($users->columns['id']->hasDefault, 'a serial default is the sequence, not a default value');
        self::assertTrue($users->columns['balance']->hasDefault);
        self::assertSame('numeric(10,2)', $users->columns['balance']->type);
        self::assertCount(3, $users->indexes, 'pkey, email unique, phone index; Postgres adds no FK index');
        self::assertSame('cascade', $users->foreignKeys[0]->onDelete);
    }

    public function test_manual_changes_are_reported(): void
    {
        DB::connection('drift_actual')->unprepared(implode('; ', [
            'CREATE TABLE audit_logs (id integer PRIMARY KEY)',
            'ALTER TABLE users ADD COLUMN legacy_code varchar(40) NULL',
            'ALTER TABLE users ALTER phone TYPE varchar(30)',
            'ALTER TABLE users ALTER balance DROP DEFAULT',
            'ALTER TABLE users ALTER active DROP NOT NULL',
            'DROP INDEX users_phone_index',
            'ALTER INDEX users_email_unique RENAME TO my_email_key',
            'ALTER TABLE users DROP CONSTRAINT users_team_id_foreign',
            'ALTER TABLE users ADD CONSTRAINT users_team_id_foreign FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE RESTRICT',
            'ALTER TABLE teams DROP COLUMN name',
        ]));

        $differences = (new Comparator)->compare($this->schema('drift_actual'), $this->schema('drift_expected'));

        self::assertSame([
            'extra table audit_logs',
            'missing column teams.name',
            'missing index teams.teams_name_unique',
            'different column users.active nullable',
            'different column users.balance default',
            'extra column users.legacy_code',
            'different column users.phone type',
            'missing index users.users_phone_index',
            'different foreign_key users.users_team_id_foreign on_delete',
        ], DriftScenario::summary($differences), 'the renamed unique index is not drift');
    }

    public function test_the_command_on_postgres(): void
    {
        foreach (self::SCHEMAS as $schema) {
            DB::connection($schema)->getSchemaBuilder()->create('migrations', function ($table) {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
            });
            DB::connection($schema)->table('migrations')->insert(['migration' => '2024_01_01_000000_create_users', 'batch' => 1]);
        }

        $pass = $this->drift();
        self::assertSame(0, $pass['exit'], $pass['stdout']);
        self::assertSame(2, $pass['report']['tables_compared']);
        self::assertSame('pgsql', $pass['report']['environment']['driver']);
        self::assertArrayHasKey('postgres_version', $pass['report']['environment']['connection']);

        DB::connection('drift_actual')->unprepared(implode('; ', [
            "ALTER TABLE users ADD COLUMN legacy_code varchar(40) DEFAULT 'top-secret-default'",
            "COMMENT ON COLUMN users.legacy_code IS 'secret-comment'",
            'CREATE INDEX audit_idx ON users (legacy_code, phone)',
        ]));

        $drift = $this->drift();
        self::assertSame(1, $drift['exit']);
        self::assertSame(['extra column users.legacy_code', 'extra index users.audit_idx'], array_map(
            fn (array $d) => "{$d['kind']} {$d['object']} {$d['table']}.{$d['name']}", $drift['report']['differences'],
        ));
        self::assertSame(['actual' => 'legacy_code, phone', 'expected' => null], $drift['report']['differences'][1]['details']['columns']);
        self::assertStringNotContainsString('secret', $drift['stdout'].$drift['stderr']);
    }

    public function test_generate_round_trip_on_postgres(): void
    {
        DB::connection('drift_actual')->unprepared(implode('; ', [
            'CREATE TABLE audit_logs (
                id bigserial PRIMARY KEY,
                user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                action varchar(50) NOT NULL,
                amount numeric(12,4),
                payload jsonb,
                flagged boolean NOT NULL DEFAULT false,
                created_at timestamp(3) without time zone,
                happened_at timestamp with time zone,
                seen_at timestamp(0) with time zone,
                code char(8),
                ip inet,
                uid uuid,
                UNIQUE (action, code)
            )',
            "ALTER TABLE users ADD COLUMN legacy_code varchar(40) DEFAULT 'top-secret-default'",
            'ALTER TABLE users ADD COLUMN manager_id bigint NULL',
            'ALTER TABLE users ADD COLUMN wallet money NULL',
            'ALTER TABLE users ADD COLUMN email_lower varchar(255) GENERATED ALWAYS AS (lower(email)) STORED',
            'CREATE INDEX users_manager_phone_index ON users (manager_id, phone)',
            'ALTER TABLE users ADD CONSTRAINT users_manager_id_foreign FOREIGN KEY (manager_id) REFERENCES users (id) ON DELETE SET NULL',
        ]));

        $r = $this->drift(['--generate' => true]);
        self::assertSame(1, $r['exit'], $r['stdout']);
        self::assertSame(['adopted' => 6, 'todos' => 5], array_slice($r['report']['generated'], 1));

        $files = glob($this->migrationsPath.'/migrations/*_adopt_schema_drift.php');
        self::assertCount(1, $files);
        self::assertStringNotContainsString('top-secret-default', file_get_contents($files[0]));

        $before = $this->schema('drift_actual');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'drift_expected', '--path' => $files[0], '--realpath' => true, '--force' => true]));

        self::assertSame([
            'different column audit_logs.flagged default',
            'extra column audit_logs.happened_at',
            'extra column users.email_lower',
            'different column users.legacy_code default',
            'extra column users.wallet',
        ], DriftScenario::summary((new Comparator)->compare($this->schema('drift_actual'), $this->schema('drift_expected'), ['migrations'])));

        self::assertSame(0, Artisan::call('migrate', ['--database' => 'drift_actual', '--path' => $files[0], '--realpath' => true, '--force' => true]));
        self::assertSame([], (new Comparator)->compare($this->schema('drift_actual'), $before, ['migrations']));
    }

    /** @return array{exit: int, stdout: string, stderr: string, report: array} */
    private function drift(array $options = []): array
    {
        $output = new CapturedOutput;
        $exit = Artisan::call('migration:drift', ['--connection' => 'drift_preflight', '--against' => 'drift_expected', '--format' => 'json'] + $options, $output);

        return [
            'exit' => $exit, 'stdout' => $output->stdout(), 'stderr' => $output->stderr(),
            'report' => json_decode($output->stdout(), true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
