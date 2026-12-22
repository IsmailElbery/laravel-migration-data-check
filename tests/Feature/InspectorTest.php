<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Inspection\Check;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;
use IsmailElbery\MigrationDataCheck\Inspection\Outcome;
use IsmailElbery\MigrationDataCheck\Inspection\Plan;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;

/**
 * The snapshot wrapper on real MySQL: two independent sessions, DDL variants
 * and forced failures. Inspector A is the "preflight" connection; writer B is
 * the "fixture" connection (or a child process).
 */
final class InspectorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 100 committed rows.
        $this->fixture()->unprepared('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(191)) ENGINE=InnoDB');
        $this->fixture()->unprepared('INSERT INTO users (email) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100) SELECT CONCAT("u", i, "@example.test") FROM n');
    }

    /** @param list<Check> $checks */
    private function inspect(array $checks, ?Inspector $inspector = null, ?Closure $beforePlan = null): Outcome
    {
        $inspector ??= new Inspector($this->app->make('db'), 2000, 1);

        return $inspector->inspect('preflight', null, 'x', function () use ($checks, $beforePlan) {
            $beforePlan?->__invoke();

            return new Plan($checks, [], ['users']);
        });
    }

    private function check(Closure $run, string $rule = 'TEST', int $line = 7): Check
    {
        return new Check($rule, $line, function (Connection $db) use ($run) {
            $run($db);

            return [];
        });
    }

    private function rows(Connection $db): int
    {
        return (int) $db->selectOne('SELECT COUNT(*) AS c FROM users')->c;
    }

    /** @return list<string> */
    private function codes(Outcome $outcome): array
    {
        return array_map(fn (InspectionError $e) => $e->code, $outcome->errors);
    }

    public function test_snapshot_starts_through_unprepared_and_is_read_only(): void
    {
        // Give the inspector write privileges for this test only, to prove the
        // transaction itself refuses writes (ER_CANT_EXECUTE_IN_READ_ONLY_TRANSACTION).
        config(['database.connections.preflight' => config('database.connections.fixture')]);
        $mysqlError = null;

        $outcome = $this->inspect([$this->check(function (Connection $db) use (&$mysqlError) {
            try {
                $db->insert("INSERT INTO users (email) VALUES ('write@example.test')");
            } catch (\Illuminate\Database\QueryException $e) {
                $mysqlError = $e->errorInfo[1] ?? null;
            }
        })]);

        self::assertSame([], $outcome->errors);
        self::assertSame(1792, $mysqlError);
        self::assertSame(100, $this->rows($this->fixture()));
        self::assertSame(1, $outcome->completed);
        self::assertTrue($outcome->reliable);
    }

    public function test_rows_committed_by_another_session_after_the_first_read_stay_invisible(): void
    {
        $first = $second = null;

        $outcome = $this->inspect([
            $this->check(function (Connection $db) use (&$first) {
                $first = $this->rows($db);
                $this->fixture()->insert("INSERT INTO users (email) VALUES ('new@example.test')");
                self::assertSame(101, $this->rows($this->fixture()));
            }),
            $this->check(function (Connection $db) use (&$second) {
                $second = $this->rows($db);
            }),
        ]);

        self::assertSame([], $outcome->errors);
        self::assertSame([100, 100], [$first, $second]);
        self::assertSame(101, $this->rows(DB::connection('preflight')), 'a new session sees the committed row');
    }

    public function test_snapshot_is_taken_at_start_not_at_the_first_read(): void
    {
        $seen = null;

        $this->inspect([
            $this->check(function (Connection $db) use (&$seen) {
                // B commits after START TRANSACTION but before A's first data read.
                $this->fixture()->insert("INSERT INTO users (email) VALUES ('early@example.test')");
                $seen = $this->rows($db);
            }),
        ]);

        self::assertSame(100, $seen);
    }

    public function test_ddl_after_the_first_read_waits_for_the_inspector_to_finish(): void
    {
        $process = null;
        $wasBlocked = false;

        $outcome = $this->inspect([$this->check(function (Connection $db) use (&$process, &$wasBlocked) {
            $this->rows($db); // A now holds a shared metadata lock on users.

            $process = proc_open([PHP_BINARY, __DIR__.'/../Support/alter_users.php'], [], $pipes, null, getenv());

            $deadline = microtime(true) + 8;
            while (microtime(true) < $deadline) {
                $waiting = $this->fixture()->selectOne(
                    "SELECT 1 AS w FROM information_schema.PROCESSLIST
                     WHERE STATE = 'Waiting for table metadata lock' AND INFO LIKE 'ALTER TABLE users%'"
                );
                if ($waiting !== null) {
                    $wasBlocked = true;
                    break;
                }
                usleep(50_000);
            }

            self::assertTrue(proc_get_status($process)['running'], 'B must still be waiting while A holds the snapshot');
        })]);

        self::assertTrue($wasBlocked, 'B never showed up as waiting for the metadata lock');
        $exit = proc_close($process);
        self::assertSame(0, $exit, 'B completes once A has rolled back and purged');

        // B may finish between A's ROLLBACK and A's second fingerprint read.
        self::assertSame([], array_diff($this->codes($outcome), ['METADATA_CHANGED']));
    }

    public function test_copy_ddl_before_the_first_read_invalidates_the_snapshot(): void
    {
        $outcome = $this->inspect([$this->check(function (Connection $db) {
            $this->fixture()->unprepared('ALTER TABLE users ADD COLUMN tmp INT, ALGORITHM=COPY');
            $this->rows($db);
        })]);

        self::assertContains('SNAPSHOT_INVALIDATED', $this->codes($outcome));
        self::assertSame('probe', $outcome->errors[0]->phase);
        self::assertSame(0, $outcome->completed);
        self::assertFalse($outcome->reliable);
    }

    public function test_instant_ddl_before_the_first_read_is_caught_by_the_fingerprint(): void
    {
        $outcome = $this->inspect([$this->check(function (Connection $db) {
            $this->fixture()->unprepared('ALTER TABLE users ADD COLUMN tmp INT, ALGORITHM=INSTANT');
            try {
                $this->rows($db);
            } catch (\Throwable) {
                // Whether or not the read errors, the fingerprint must differ.
            }
        })]);

        self::assertContains('METADATA_CHANGED', $this->codes($outcome));
        self::assertFalse($outcome->reliable);
    }

    public function test_a_slow_probe_hits_max_execution_time(): void
    {
        $outcome = $this->inspect([$this->check(function (Connection $db) {
            $db->select('SELECT COUNT(*) FROM users a, users b, users c, users d, users e WHERE SLEEP(0) = 0');
        }, 'DC001', 11)]);

        self::assertSame(['PROBE_TIMEOUT'], $this->codes($outcome));
        self::assertSame('DC001', $outcome->errors[0]->rule);
        self::assertSame(11, $outcome->errors[0]->line);
    }

    public function test_the_inspector_never_waits_indefinitely_behind_running_ddl(): void
    {
        $this->fixture()->unprepared('LOCK TABLES users WRITE');

        try {
            $started = microtime(true);
            $outcome = $this->inspect([$this->check(fn (Connection $db) => $this->rows($db))]);
            $elapsed = microtime(true) - $started;
        } finally {
            $this->fixture()->unprepared('UNLOCK TABLES');
        }

        self::assertSame(['LOCK_WAIT_TIMEOUT'], $this->codes($outcome));
        self::assertLessThan(5, $elapsed);
    }

    public function test_the_lock_wait_must_be_shorter_than_the_execution_limit(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Inspector($this->app->make('db'), 1000, 1);
    }

        public function test_a_snapshot_that_cannot_start_is_a_setup_error_and_the_connection_is_purged(): void
    {
        $outcome = $this->inspect(
            [$this->check(fn () => null)],
            // An open transaction makes SET TRANSACTION ISOLATION LEVEL fail (1568).
            beforePlan: fn () => DB::connection('preflight')->unprepared('START TRANSACTION'),
        );

        self::assertSame(['SNAPSHOT_FAILED'], $this->codes($outcome));
        self::assertSame('snapshot', $outcome->errors[0]->phase);
        self::assertSame(0, $outcome->completed);
        self::assertArrayNotHasKey('preflight', DB::getConnections());
    }

    public function test_a_lost_connection_keeps_the_probe_error_and_records_the_failed_rollback(): void
    {
        $outcome = $this->inspect([$this->check(function (Connection $db) {
            $id = $db->selectOne('SELECT CONNECTION_ID() AS id')->id;
            $this->fixture()->unprepared("KILL {$id}");
            $this->rows($db);
        }, 'DC002', 12)]);

        self::assertSame(['CONNECTION_LOST', 'ROLLBACK_FAILED'], $this->codes($outcome));
        self::assertSame(['probe', 'cleanup'], array_map(fn ($e) => $e->phase, $outcome->errors));
        self::assertSame('DC002', $outcome->errors[0]->rule);
        self::assertSame(0, $outcome->completed);
        self::assertArrayNotHasKey('preflight', DB::getConnections());
    }

    public function test_a_cleanup_only_failure_keeps_every_completed_check(): void
    {
        $outcome = $this->inspect([
            $this->check(fn (Connection $db) => $this->rows($db)),
            $this->check(function (Connection $db) {
                $this->rows($db);
                $id = $db->selectOne('SELECT CONNECTION_ID() AS id')->id;
                $this->fixture()->unprepared("KILL {$id}");
            }),
        ]);

        self::assertSame(['ROLLBACK_FAILED'], $this->codes($outcome));
        self::assertSame(2, $outcome->completed);
        self::assertTrue($outcome->reliable, 'reads taken inside the snapshot stay valid');
    }

    public function test_a_failing_purge_is_recorded(): void
    {
        $manager = new class($this->app, $this->app['db.factory']) extends DatabaseManager
        {
            public int $purges = 0;

            public function purge($name = null)
            {
                if (++$this->purges === 2) {
                    parent::purge($name);
                    throw new \RuntimeException('purge failed with a secret: hunter2');
                }

                parent::purge($name);
            }
        };

        $outcome = $this->inspect([$this->check(fn (Connection $db) => $this->rows($db))], new Inspector($manager, 2000, 1));

        self::assertSame(['PURGE_FAILED'], $this->codes($outcome));
        self::assertSame(1, $outcome->completed);
        self::assertStringNotContainsString('hunter2', serialize($outcome));
    }

    public function test_no_error_ever_carries_an_exception_message(): void
    {
        $outcome = $this->inspect([$this->check(function () {
            throw new \RuntimeException("SELECT * FROM users WHERE password = 'hunter2'");
        })]);

        self::assertSame(['PROBE_FAILED'], $this->codes($outcome));
        self::assertStringNotContainsString('hunter2', serialize($outcome));
        self::assertStringNotContainsString('SELECT', serialize($outcome));
    }

    public function test_queries_are_counted_including_setup_and_cleanup(): void
    {
        $outcome = $this->inspect([$this->check(fn (Connection $db) => $this->rows($db))]);

        // version, 3 session settings, replica status, 2 fingerprint reads,
        // isolation, start, the probe, rollback, 2 fingerprint reads again.
        self::assertGreaterThanOrEqual(12, $outcome->queries);
    }
}
