<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use Throwable;

/**
 * Owns the inspection connection from start to finish:
 *
 *   setup     fresh dedicated connection, server check, session limits
 *   metadata  already-applied check, metadata, plan, fingerprint
 *   snapshot  START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT
 *   probe     the planned checks, stopping at the first failure
 *   cleanup   ROLLBACK, fingerprint again, purge
 *
 * A failure is reduced to a phase and a fixed code; the Throwable is dropped
 * and never reaches a result. Cleanup failures are recorded, never thrown, so
 * they cannot replace the original error.
 */
final class Inspector
{
    /**
     * Seconds the inspector waits for a metadata lock before giving up.
     * Shorter than MAX_EXECUTION_TIME on purpose: max_execution_time also
     * counts the lock wait, and with equal limits a wait behind DDL would
     * randomly be reported as PROBE_TIMEOUT instead of LOCK_WAIT_TIMEOUT.
     */
    public const LOCK_WAIT_TIMEOUT = 3;

    /** Milliseconds each read-only SELECT may run. */
    public const MAX_EXECUTION_TIME = 5000;

    /** PDO::ATTR_PERSISTENT */
    private const ATTR_PERSISTENT = 12;

    public function __construct(
        private readonly DatabaseManager $manager,
        private readonly int $maxExecutionTimeMs = self::MAX_EXECUTION_TIME,
        private readonly int $lockWaitTimeout = self::LOCK_WAIT_TIMEOUT,
    ) {
        if ($lockWaitTimeout < 1 || $lockWaitTimeout * 1000 >= $maxExecutionTimeMs) {
            throw new \InvalidArgumentException('The lock wait timeout must be at least 1 s and shorter than the max execution time.');
        }
    }

    /**
     * @param  Closure(MetadataReader): Plan  $planner
     */
    public function inspect(string $name, ?string $migrationsTable, string $migration, Closure $planner): Outcome
    {
        $errors = [];
        $findings = [];
        $environment = [];
        $planned = $completed = $skipped = $queries = 0;
        $reliable = true;
        $applied = false;
        $before = null;
        $phase = 'setup';
        $current = null;
        /** @var Connection|null $db */
        $db = null;
        $reader = null;

        try {
            $this->assertDedicatedMysql(config("database.connections.{$name}"));

            // Never reuse a connection the application already opened.
            $this->manager->purge($name);
            $db = $this->manager->connection($name);
            $db->beforeExecuting(function () use (&$queries) {
                $queries++;
            });
            $db->setReconnector(static function () {
                throw new InspectionFailure('CONNECTION_LOST');
            });

            $version = (string) $db->selectOne('SELECT VERSION() AS v')->v;
            $environment['mysql_version'] = $version;
            if (str_contains(strtolower($version), 'mariadb') || version_compare($version, '8.0.0', '<')) {
                throw new InspectionFailure('UNSUPPORTED_SERVER');
            }

            $db->unprepared('SET SESSION max_execution_time = '.$this->maxExecutionTimeMs);
            $db->unprepared('SET SESSION lock_wait_timeout = '.$this->lockWaitTimeout);
            $db->unprepared('SET SESSION group_concat_max_len = 1048576');
            $environment += $this->replicaLag($db);

            $phase = 'metadata';
            $reader = new MetadataReader($db);

            $applied = $migrationsTable !== null && $reader->migrationRecorded($migrationsTable, $migration);

            // No early return in this block: the finally clause must always be
            // able to add cleanup errors to the outcome built after it.
            if (! $applied) {
                $plan = $planner($reader);
                $findings = $plan->findings;
                $planned = count($plan->checks);
                $skipped = $plan->skipped;
            }

            if (! $applied && $planned > 0) {
                $before = $reader->fingerprint($plan->tables);

                $phase = 'snapshot';
                // unprepared(): MySQL does not accept every transaction statement
                // through the prepared-statement protocol Laravel's MySQL driver uses.
                $db->unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $db->unprepared('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');
                $environment['snapshot'] = 'repeatable-read, read-only';

                $phase = 'probe';
                foreach ($plan->checks as $check) {
                    $current = $check;
                    array_push($findings, ...$check->run($db));
                    $completed++;
                }
                $current = null;
            }
        } catch (Throwable $e) {
            $code = self::classify($e, $phase);
            if ($code === 'SNAPSHOT_INVALIDATED') {
                $reliable = false;
            }
            $errors[] = new InspectionError($phase, $code, $current?->rule, $current?->line);
        } finally {
            $rolledBack = false;
            if ($db !== null) {
                try {
                    // A no-op when no transaction is open.
                    $db->unprepared('ROLLBACK');
                    $rolledBack = true;
                } catch (Throwable) {
                    $errors[] = new InspectionError('cleanup', 'ROLLBACK_FAILED');
                }
            }

            // Compare the metadata again, on the same connection, before purge.
            // Skipped when ROLLBACK failed: the connection is gone, and the
            // run already ends in ERROR.
            if ($rolledBack && $before !== null && $reader !== null) {
                try {
                    if ($reader->fingerprint($plan->tables) !== $before) {
                        $reliable = false;
                        $errors[] = new InspectionError('cleanup', 'METADATA_CHANGED');
                    }
                } catch (Throwable) {
                    $errors[] = new InspectionError('cleanup', 'METADATA_RECHECK_FAILED');
                }
            }

            try {
                // purge() also forgets the connection; disconnect() alone would not.
                $this->manager->purge($name);
            } catch (Throwable) {
                $errors[] = new InspectionError('cleanup', 'PURGE_FAILED');
            }
        }

        return $this->outcome($findings, $errors, $planned, $completed, $skipped, $queries, $reliable, $applied, $environment);
    }

    /**
     * MySQL error numbers are not secret, so they give precise, safe codes.
     */
    public static function classify(Throwable $e, string $phase): string
    {
        if ($e instanceof InspectionFailure) {
            return $e->errorCode;
        }

        $mysql = null;
        for ($t = $e; $t !== null && $mysql === null; $t = $t->getPrevious()) {
            if ($t instanceof \PDOException && isset($t->errorInfo[1])) {
                $mysql = (int) $t->errorInfo[1];
            }
        }

        return match (true) {
            $mysql === 3024 => 'PROBE_TIMEOUT',        // max_execution_time exceeded
            $mysql === 1205 => 'LOCK_WAIT_TIMEOUT',    // lock_wait_timeout exceeded
            $mysql === 1412 => 'SNAPSHOT_INVALIDATED', // table definition changed after START
            in_array($mysql, [1044, 1045, 1142, 1143, 1227], true) => 'ACCESS_DENIED',
            in_array($mysql, [2002, 2003, 2005, 2006, 2013], true) => 'CONNECTION_FAILED',
            $phase === 'setup' => 'SETUP_FAILED',
            $phase === 'metadata' => 'METADATA_FAILED',
            $phase === 'snapshot' => 'SNAPSHOT_FAILED',
            default => 'PROBE_FAILED',
        };
    }

    /** @param  array<string, mixed>|null  $config */
    private function assertDedicatedMysql(mixed $config): void
    {
        if (! is_array($config) || $config === []) {
            throw new InspectionFailure('CONNECTION_NOT_CONFIGURED');
        }

        if (($config['driver'] ?? null) !== 'mysql') {
            throw new InspectionFailure('UNSUPPORTED_DRIVER');
        }

        if (isset($config['read']) || isset($config['write'])
            || ($config['prefix'] ?? '') !== ''
            || ! empty($config['options'][self::ATTR_PERSISTENT])) {
            throw new InspectionFailure('UNSUPPORTED_CONNECTION_CONFIG');
        }
    }

    /**
     * Replica lag needs REPLICATION CLIENT, which a read-only account
     * normally lacks. Without it, report unknown; never widen privileges.
     *
     * @return array<string, int|string|null>
     */
    private function replicaLag(Connection $db): array
    {
        try {
            $row = $db->selectOne('SHOW REPLICA STATUS');
        } catch (Throwable) {
            return ['replica_lag_seconds' => null, 'replica_lag_source' => 'unknown'];
        }

        if ($row === null) {
            return ['replica_lag_seconds' => null, 'replica_lag_source' => 'not_a_replica'];
        }

        $lag = ((array) $row)['Seconds_Behind_Source'] ?? null;

        return ['replica_lag_seconds' => $lag === null ? null : (int) $lag, 'replica_lag_source' => 'replica_status'];
    }

    /**
     * @param  list<Finding>  $findings
     * @param  list<InspectionError>  $errors
     * @param  array<string, string|int|null>  $environment
     */
    private function outcome(
        array $findings, array $errors, int $planned, int $completed, int $skipped,
        int $queries, bool $reliable, bool $applied, array $environment,
    ): Outcome {
        return new Outcome($findings, $errors, $planned, $completed, $skipped, $queries, $reliable, $applied, $environment);
    }
}
