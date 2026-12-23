<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature\Postgres;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use IsmailElbery\MigrationDataCheck\Inspection\Check;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;
use IsmailElbery\MigrationDataCheck\Inspection\Outcome;
use IsmailElbery\MigrationDataCheck\Inspection\Plan;
use IsmailElbery\MigrationDataCheck\Tests\PostgresTestCase;

/**
 * The inspector's guarantees on real PostgreSQL: snapshot, limits, failures,
 * the fingerprint, and the command end to end.
 */
final class PostgresInspectorTest extends PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture()->unprepared('CREATE TABLE users (id int PRIMARY KEY, email varchar(191) NULL)');
        $this->fixture()->unprepared("INSERT INTO users SELECT i, 'u' || i || '@example.test' FROM generate_series(1, 100) AS i");
    }

    /** @param list<Check> $checks */
    private function inspect(array $checks, ?Closure $beforePlan = null): Outcome
    {
        return (new Inspector($this->app->make('db'), 2000, 1))->inspect('preflight', null, 'x', function () use ($checks, $beforePlan) {
            $beforePlan?->__invoke();

            return new Plan($checks, [], ['users']);
        });
    }

    private function check(Closure $run): Check
    {
        return new Check('TEST', 7, function (Connection $db) use ($run) {
            $run($db);

            return [];
        });
    }

    private function rows(Connection $db): int
    {
        return (int) $db->selectOne('SELECT COUNT(*) AS c FROM users')->c;
    }

    /** @return list<string> */
    private static function codes(Outcome $outcome): array
    {
        return array_map(fn ($e) => $e->code, $outcome->errors);
    }

    public function test_environment_and_a_read_only_snapshot(): void
    {
        $session = null;
        $outcome = $this->inspect([$this->check(function (Connection $db) use (&$session) {
            $session = [
                $db->selectOne('SHOW transaction_read_only')->transaction_read_only,
                $db->selectOne('SHOW transaction_isolation')->transaction_isolation,
                $db->selectOne('SHOW statement_timeout')->statement_timeout,
                $db->selectOne('SHOW lock_timeout')->lock_timeout,
            ];
        })]);

        self::assertSame([], $outcome->errors);
        self::assertSame(['on', 'repeatable read', '2s', '1s'], $session);
        self::assertSame('repeatable-read, read-only', $outcome->environment['snapshot']);
        self::assertMatchesRegularExpression('/^\d+(\.\d+)?/', (string) $outcome->environment['postgres_version']);
        self::assertSame('not_a_replica', $outcome->environment['replica_lag_source']);
    }

    public function test_rows_committed_after_the_first_read_stay_invisible(): void
    {
        $seen = [];
        $outcome = $this->inspect([
            $this->check(function (Connection $db) use (&$seen) {
                $seen[] = $this->rows($db);
                $this->fixture()->insert("INSERT INTO users VALUES (101, 'late')");
            }),
            $this->check(function (Connection $db) use (&$seen) {
                $seen[] = $this->rows($db);
            }),
        ]);

        self::assertSame([], $outcome->errors);
        self::assertSame([100, 100], $seen);
    }

    public function test_a_slow_probe_hits_statement_timeout(): void
    {
        $outcome = $this->inspect([$this->check(fn (Connection $db) => $db->select('SELECT pg_sleep(3)'))]);

        self::assertSame(['PROBE_TIMEOUT'], self::codes($outcome));
        self::assertSame(0, $outcome->completed);
    }

    public function test_the_inspector_never_waits_indefinitely_behind_a_lock(): void
    {
        $this->fixture()->beginTransaction();
        $this->fixture()->unprepared('LOCK TABLE users IN ACCESS EXCLUSIVE MODE');

        try {
            $started = microtime(true);
            $outcome = $this->inspect([$this->check(fn (Connection $db) => $this->rows($db))]);
            $waited = microtime(true) - $started;
        } finally {
            $this->fixture()->rollBack();
        }

        self::assertSame(['LOCK_WAIT_TIMEOUT'], self::codes($outcome));
        self::assertLessThan(1.9, $waited, 'lock_timeout (1 s) must fire before statement_timeout (2 s)');
    }

    public function test_a_lost_connection_is_never_retried(): void
    {
        $outcome = $this->inspect([$this->check(function (Connection $db) {
            $pid = $db->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $this->fixture()->select('SELECT pg_terminate_backend(?)', [$pid]);
            $this->rows($db);
        })]);

        self::assertContains(self::codes($outcome)[0], ['CONNECTION_LOST', 'CONNECTION_FAILED']);
        self::assertSame(0, $outcome->completed);
    }

    public function test_a_truncate_before_the_snapshot_is_caught_by_the_fingerprint(): void
    {
        // TRUNCATE gives the table a new file: a snapshot taken afterwards would
        // see it empty. The column definitions do not change; relfilenode does.
        $outcome = $this->inspect(
            [$this->check(fn (Connection $db) => $this->rows($db))],
            function () {
                Event::listen(QueryExecuted::class, function (QueryExecuted $e) {
                    static $done = false;
                    if (! $done && $e->connectionName === 'preflight' && str_contains($e->sql, 'md5(')) {
                        $done = true;
                        $this->fixture()->unprepared('TRUNCATE users');
                    }
                });
            },
        );

        self::assertSame(['METADATA_CHANGED'], self::codes($outcome));
        self::assertFalse($outcome->reliable);
    }

    public function test_command_end_to_end_without_values_in_any_output(): void
    {
        $this->fixture()->unprepared('CREATE TABLE teams (id bigint PRIMARY KEY)');
        $this->fixture()->unprepared("CREATE TABLE posts (id int PRIMARY KEY, team_id bigint NULL, status varchar(40) NULL, n bigint NULL)");
        $this->fixture()->unprepared("INSERT INTO posts VALUES (1, 987654321, 'secret-status-value', 1234567), (2, NULL, NULL, NULL)");
        $this->tableMigration('leak.php', 'posts', implode(' ', [
            "\$table->foreign('team_id')->references('id')->on('teams');",
            "\$table->string('status', 5)->nullable()->change();",
            "\$table->smallInteger('n')->nullable()->change();",
            "\$table->date('born_on');",
        ]));

        foreach (['json', 'text', 'github'] as $format) {
            $r = $this->runCheck(['--file' => 'leak.php', '--format' => $format]);

            self::assertSame(1, $r['exit'], $format);
            foreach (['987654321', 'secret-status-value', '1234567'] as $value) {
                self::assertStringNotContainsString($value, $r['stdout'].$r['stderr'], $format);
            }
        }

        $report = $this->report(['--file' => 'leak.php']);
        self::assertSame(['DC005 CONFLICT orphans', 'DC003 CONFLICT', 'DC006 CONFLICT', 'DC008 CONFLICT null_rows'], self::findingCodes($report['findings']));
        self::assertSame(['pgsql', 'not_applicable', 'driver'], [$report['environment']['driver'], $report['environment']['migration_strict_mode'], $report['environment']['mode_source']]);
        self::assertArrayNotHasKey('mysql_version', $report['environment']);
    }

    public function test_pending_migrations_run_in_order_and_really_fail_as_predicted(): void
    {
        $this->fixture()->unprepared('CREATE TABLE posts (id int PRIMARY KEY, team_id bigint NULL)');
        $this->fixture()->unprepared('INSERT INTO posts VALUES (1, 7), (2, NULL)');
        $this->fixture()->unprepared('CREATE TABLE migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch int NOT NULL)');
        $this->fixture()->unprepared("INSERT INTO migrations (migration, batch) VALUES ('2026_01_01_000000_done', 1)");
        $this->tableMigration('2026_01_01_000000_done.php', 'users', "\$table->string('email', 2)->change();");
        $this->migrationWithUp('2026_01_01_000001_teams.php', "Schema::create('teams', function (Blueprint \$table) { \$table->id(); });");
        $this->tableMigration('2026_01_01_000002_posts.php', 'posts', "\$table->foreign('team_id')->references('id')->on('teams');");

        $report = $this->report(['--pending' => true]);

        self::assertSame(['pending', 'CONFLICT', 1], [$report['mode'], $report['status'], $report['exit_code']]);
        self::assertSame(['PASS', 'CONFLICT'], array_column($report['files'], 'status'));
        self::assertSame(['DC005 CONFLICT orphans'], self::findingCodes($report['files'][1]['findings']));

        try {
            Artisan::call('migrate', ['--force' => true]);
            $state = null;
        } catch (QueryException $e) {
            $state = $e->errorInfo[0];
        }

        self::assertSame('23503', $state);
        // Each migration runs in its own transaction: teams is committed, the failed one leaves nothing.
        self::assertSame(['2026_01_01_000000_done', '2026_01_01_000001_teams'], $this->fixture()->table('migrations')->orderBy('id')->pluck('migration')->all());
        self::assertSame([], $this->fixture()->getSchemaBuilder()->getForeignKeys('posts'));
    }

    public function test_pending_follows_a_renamed_column(): void
    {
        $this->fixture()->unprepared('CREATE TABLE teams (id bigint PRIMARY KEY)');
        $this->fixture()->unprepared('CREATE TABLE posts (id int PRIMARY KEY, team bigint NULL)');
        $this->fixture()->unprepared('INSERT INTO teams VALUES (1)');
        $this->fixture()->unprepared('INSERT INTO posts VALUES (1, 1), (2, 99)');
        $this->tableMigration('2026_01_01_000001_rename.php', 'posts', "\$table->renameColumn('team', 'team_id');");
        $this->tableMigration('2026_01_01_000002_fk.php', 'posts', "\$table->foreign('team_id')->references('id')->on('teams');");

        $report = $this->report(['--pending' => true]);

        self::assertSame(['PASS', 'CONFLICT'], array_column($report['files'], 'status'));
        self::assertSame(['DC005 CONFLICT orphans'], self::findingCodes($report['files'][1]['findings']));

        try {
            Artisan::call('migrate', ['--force' => true]);
            $state = null;
        } catch (QueryException $e) {
            $state = $e->errorInfo[0];
        }

        self::assertSame('23503', $state);
    }

    public function test_drivers_must_match(): void
    {
        $this->app['config']->set('database.connections.other', ['driver' => 'mysql', 'host' => 'unused', 'database' => 'unused']);
        $this->app['config']->set('database.connections.lite', ['driver' => 'sqlite', 'database' => ':memory:']);
        $this->tableMigration('x.php', 'users', "\$table->unique('email');");

        $mismatch = $this->report(['--file' => 'x.php', '--migration-connection' => 'other']);
        $unsupported = $this->report(['--file' => 'x.php', '--migration-connection' => 'lite']);

        self::assertSame(['DRIVER_MISMATCH'], array_column($mismatch['errors'], 'code'));
        self::assertSame(['TARGET_UNSUPPORTED_DRIVER'], array_column($unsupported['errors'], 'code'));
        self::assertSame(3, $mismatch['exit_code']);
    }
}
