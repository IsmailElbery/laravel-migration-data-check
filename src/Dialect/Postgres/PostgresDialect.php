<?php

namespace IsmailElbery\MigrationDataCheck\Dialect\Postgres;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\IntegerType;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Dialect\Dialect;
use IsmailElbery\MigrationDataCheck\Inspection\InspectionFailure;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use Throwable;

/**
 * PostgreSQL 14+. Behavior measured on 14 and 17 (see the v0.3 spike in the
 * plan): Postgres never coerces a value silently, except trailing spaces cut
 * by a shorter varchar, so there is no strict mode to estimate.
 */
final class PostgresDialect implements Dialect
{
    public const MINIMUM_VERSION = 140000;

    /** Seconds an idle session inside the snapshot may live, if this process stalls. */
    private const IDLE_IN_TRANSACTION_TIMEOUT = 60;

    /** Existing column types a unique or primary key is checked on: equality is plain on all of them. */
    private const INDEXABLE = [
        'varchar', 'char', 'text', 'smallint', 'int', 'bigint', 'decimal', 'boolean',
        'date', 'time', 'timestamp', 'timestamptz', 'uuid', 'bytea',
    ];

    private const INTEGERS = ['smallint', 'int', 'bigint'];

    private const STRINGS = ['varchar', 'char', 'text'];

    public function driver(): string
    {
        return 'pgsql';
    }

    public function label(): string
    {
        return 'PostgreSQL';
    }

    public function migrationMode(array $config): array
    {
        return [StrictMode::Enabled, ['migration_strict_mode' => 'not_applicable', 'mode_source' => 'driver']];
    }

    public function setUpSession(Connection $db, int $maxExecutionTimeMs, int $lockWaitTimeout): array
    {
        $row = $db->selectOne("SELECT current_setting('server_version_num')::int AS num, current_setting('server_version') AS version");
        $environment = ['postgres_version' => (string) $row->version];

        if ((int) $row->num < self::MINIMUM_VERSION) {
            throw new InspectionFailure('UNSUPPORTED_SERVER', $environment);
        }

        // SET cannot take bind parameters; the values are integers from the Inspector.
        $db->unprepared('SET statement_timeout = '.(int) $maxExecutionTimeMs);
        $db->unprepared('SET lock_timeout = '.((int) $lockWaitTimeout * 1000));
        $db->unprepared('SET idle_in_transaction_session_timeout = '.(self::IDLE_IN_TRANSACTION_TIMEOUT * 1000));
        $db->unprepared('SET default_transaction_read_only = on');

        return $environment + $this->replicaLag($db);
    }

    public function metadata(Connection $db): MetadataReader
    {
        return new PostgresMetadataReader($db);
    }

    /** The snapshot is fixed by the first query after BEGIN. */
    public function beginSnapshot(Connection $db): string
    {
        $db->unprepared('BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return 'repeatable-read, read-only';
    }

    /** Outside a transaction, ROLLBACK is a warning, not an error. */
    public function rollback(Connection $db): void
    {
        $db->unprepared('ROLLBACK');
    }

    /** SQLSTATE codes, never the message. */
    public function errorCode(Throwable $e): ?string
    {
        $state = null;
        for ($t = $e; $t !== null && $state === null; $t = $t->getPrevious()) {
            if ($t instanceof \PDOException && is_string($t->errorInfo[0] ?? null)) {
                $state = $t->errorInfo[0];
            }
        }

        return match (true) {
            $state === null => null,
            $state === '57014' => 'PROBE_TIMEOUT',      // statement_timeout
            $state === '55P03' => 'LOCK_WAIT_TIMEOUT',  // lock_timeout
            in_array($state, ['42501', '28000', '28P01'], true) => 'ACCESS_DENIED',
            str_starts_with($state, '08'), in_array($state, ['57P01', '57P02', '57P03'], true) => 'CONNECTION_FAILED',
            default => null,
        };
    }

    public function unsupportedTable(TableMetadata $table): ?string
    {
        return $table->tableType === 'BASE TABLE' ? null : 'not_base_table';
    }

    /**
     * Laravel compiles change() on Postgres to ALTER COLUMN ... TYPE plus
     * DROP DEFAULT, DROP IDENTITY IF EXISTS and COMMENT ... IS NULL, unless
     * the chain restates them. TYPE without COLLATE resets the collation.
     */
    public function attributesDroppedBy(ColumnChange $change, ColumnMetadata $column): array
    {
        $dropped = [];

        if ($column->autoIncrement && ! $change->autoIncrement) {
            // A serial's sequence default, or an identity: the next insert fails.
            $dropped[] = 'auto_increment';
        } elseif ($column->hasDefault && ! $change->restates('default')) {
            $dropped[] = 'default';
        }

        if ($column->hasComment && ! $change->restates('comment')) {
            $dropped[] = 'comment';
        }

        if ($column->collation !== null && ! $change->restates('collation')) {
            $dropped[] = 'collation';
        }

        return $dropped;
    }

    /** text and varchar convert to varchar(n) the same way: long values fail, trailing spaces are trimmed. */
    public function resizableString(ColumnMetadata $column): bool
    {
        return in_array($column->type, ['varchar', 'text'], true);
    }

    public function indexable(ColumnMetadata $column): bool
    {
        return in_array($column->type, self::INDEXABLE, true);
    }

    /** No unsigned types; tinyInteger becomes smallint and mediumInteger becomes integer. */
    public function integerTarget(ColumnChange $change): array
    {
        $type = IntegerType::fromBlueprint($change->type)[0];

        return [match ($type) {
            IntegerType::Tiny => IntegerType::Small,
            IntegerType::Medium => IntegerType::Regular,
            default => $type,
        }, false];
    }

    /** Laravel 12 and 13 compile it to "TYPE varchar(255) check (...)", which Postgres rejects (42601). */
    public function supportsEnumChange(): bool
    {
        return false;
    }

    /**
     * A foreign key needs an equality operator in the parent index's operator
     * family: integers of any size match each other, and text types match
     * each other, but an integer never matches a string (42804).
     */
    public function foreignKeyTypesCompatible(ColumnMetadata $child, ColumnMetadata $parent): ?bool
    {
        $childInt = in_array($child->type, self::INTEGERS, true);
        $parentInt = in_array($parent->type, self::INTEGERS, true);
        $childString = in_array($child->type, self::STRINGS, true);
        $parentString = in_array($parent->type, self::STRINGS, true);

        return match (true) {
            $childInt && $parentInt, $childString && $parentString => true,
            ($childInt && $parentString) || ($childString && $parentInt) => false,
            $child->type === $parent->type => true,
            default => null,
        };
    }

    public function addedColumn(AddColumn $add, TableMetadata $table): ?ColumnMetadata
    {
        $type = match ($add->type) {
            'foreignId', 'unsignedBigInteger', 'bigInteger' => 'bigint',
            'unsignedInteger', 'integer' => 'int',
            'foreignUuid', 'uuid' => 'uuid',
            'foreignUlid', 'ulid' => 'char',
            default => null,
        };

        return $type === null ? null : new ColumnMetadata(
            $type, null, $add->nullable, null, null, false,
            $add->hasDefault, false, false, $table, $type,
        );
    }

    /** Postgres gives existing rows NULL and refuses it (23502), whatever the type. */
    public function implicitFill(AddColumn $add): ?array
    {
        return ['null_rows'];
    }

    /**
     * pg_is_in_recovery() and pg_last_xact_replay_timestamp() need no
     * privilege. An idle primary-replica pair also reports growing lag.
     *
     * @return array<string, int|string|null>
     */
    private function replicaLag(Connection $db): array
    {
        try {
            $row = $db->selectOne('SELECT pg_is_in_recovery() AS replica,
                EXTRACT(EPOCH FROM now() - pg_last_xact_replay_timestamp())::bigint AS lag');
        } catch (Throwable) {
            return ['replica_lag_seconds' => null, 'replica_lag_source' => 'unknown'];
        }

        if (! $row->replica) {
            return ['replica_lag_seconds' => null, 'replica_lag_source' => 'not_a_replica'];
        }

        return $row->lag === null
            ? ['replica_lag_seconds' => null, 'replica_lag_source' => 'unknown']
            : ['replica_lag_seconds' => (int) $row->lag, 'replica_lag_source' => 'replay_timestamp'];
    }
}
