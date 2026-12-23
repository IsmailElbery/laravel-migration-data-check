<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Dialect\Dialect;
use IsmailElbery\MigrationDataCheck\Dialect\Dialects;
use IsmailElbery\MigrationDataCheck\Drift\SchemaRead;
use Throwable;

/**
 * Owns the inspection connection from start to finish:
 *
 *   setup     fresh dedicated connection, server check, session limits
 *   metadata  already-applied check, metadata, plan, fingerprint
 *   snapshot  the dialect's read-only consistent snapshot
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
     * @param  Closure(MetadataReader, Dialect): Plan  $planner
     */
    /**
     * @param  string|null  $migration  the migration to look up in the migrations table, or null
     *                                  when the planner chooses the files itself (--pending)
     */
    public function inspect(string $name, ?string $migrationsTable, ?string $migration, Closure $planner): Outcome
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
        $dialect = null;

        try {
            $dialect = $this->dialectFor(config("database.connections.{$name}"));

            // Never reuse a connection the application already opened.
            $this->manager->purge($name);
            $db = $this->manager->connection($name);
            $db->beforeExecuting(function () use (&$queries) {
                $queries++;
            });
            $db->setReconnector(static function () {
                throw new InspectionFailure('CONNECTION_LOST');
            });

            $environment += $dialect->setUpSession($db, $this->maxExecutionTimeMs, $this->lockWaitTimeout);

            $phase = 'metadata';
            $reader = $dialect->metadata($db);

            $applied = $migrationsTable !== null && $migration !== null && $reader->migrationRecorded($migrationsTable, $migration);

            // No early return in this block: the finally clause must always be
            // able to add cleanup errors to the outcome built after it.
            if (! $applied) {
                $plan = $planner($reader, $dialect);
                $findings = $plan->findings;
                $planned = count($plan->checks);
                $skipped = $plan->skipped;
            }

            if (! $applied && $planned > 0) {
                $before = $reader->fingerprint($plan->tables);

                $phase = 'snapshot';
                $environment['snapshot'] = $dialect->beginSnapshot($db);

                $phase = 'probe';
                foreach ($plan->checks as $check) {
                    $current = $check;
                    array_push($findings, ...$check->run($db));
                    $completed++;
                }
                $current = null;
            }
        } catch (Throwable $e) {
            if ($e instanceof InspectionFailure) {
                $environment += $e->environment;
            }
            $code = self::classify($e, $phase, $dialect);
            if ($code === 'SNAPSHOT_INVALIDATED') {
                $reliable = false;
            }
            $errors[] = new InspectionError($phase, $code, $current?->rule, $current?->line, $current?->file);
        } finally {
            $rolledBack = false;
            if ($db !== null) {
                try {
                    // A no-op when no transaction is open.
                    $dialect->rollback($db);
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
     * migration:drift: the whole catalog and the migration history of one
     * connection, read inside one read-only snapshot. Same connection rules,
     * session limits, error codes and cleanup as inspect(); no row is read.
     */
    public function readSchema(string $name, string $migrationsTable): SchemaRead
    {
        $errors = [];
        $environment = [];
        $schema = null;
        $migrations = [];
        $phase = 'setup';
        /** @var Connection|null $db */
        $db = null;
        $dialect = null;

        try {
            $dialect = $this->dialectFor(config("database.connections.{$name}"));

            $this->manager->purge($name);
            $db = $this->manager->connection($name);
            $db->setReconnector(static function () {
                throw new InspectionFailure('CONNECTION_LOST');
            });

            $environment += $dialect->setUpSession($db, $this->maxExecutionTimeMs, $this->lockWaitTimeout);

            $phase = 'snapshot';
            $environment['snapshot'] = $dialect->beginSnapshot($db);

            $phase = 'metadata';
            $reader = $dialect->metadata($db);
            $migrations = $reader->ranMigrations($migrationsTable);
            $schema = $reader->schema();
        } catch (Throwable $e) {
            if ($e instanceof InspectionFailure) {
                $environment += $e->environment;
            }
            $schema = null;
            $errors[] = new InspectionError($phase, self::classify($e, $phase, $dialect));
        } finally {
            if ($db !== null) {
                try {
                    $dialect->rollback($db);
                } catch (Throwable) {
                    $errors[] = new InspectionError('cleanup', 'ROLLBACK_FAILED');
                }
            }

            try {
                $this->manager->purge($name);
            } catch (Throwable) {
                $errors[] = new InspectionError('cleanup', 'PURGE_FAILED');
            }
        }

        return new SchemaRead($schema, $migrations, $environment, $errors);
    }

    public static function classify(Throwable $e, string $phase, ?Dialect $dialect = null): string
    {
        if ($e instanceof InspectionFailure) {
            return $e->errorCode;
        }

        return $dialect?->errorCode($e) ?? match ($phase) {
            'setup' => 'SETUP_FAILED',
            'metadata' => 'METADATA_FAILED',
            'snapshot' => 'SNAPSHOT_FAILED',
            default => 'PROBE_FAILED',
        };
    }

    /** The inspection connection must exist, be dedicated, and use a supported driver. */
    private function dialectFor(mixed $config): Dialect
    {
        if (! is_array($config) || $config === []) {
            throw new InspectionFailure('CONNECTION_NOT_CONFIGURED');
        }

        $dialect = Dialects::for($config['driver'] ?? null);

        if ($dialect === null) {
            throw new InspectionFailure('UNSUPPORTED_DRIVER');
        }

        if (isset($config['read']) || isset($config['write'])
            || ($config['prefix'] ?? '') !== ''
            || ! empty($config['options'][self::ATTR_PERSISTENT])) {
            throw new InspectionFailure('UNSUPPORTED_CONNECTION_CONFIG');
        }

        return $dialect;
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
