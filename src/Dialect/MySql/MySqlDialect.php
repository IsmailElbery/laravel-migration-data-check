<?php

namespace IsmailElbery\MigrationDataCheck\Dialect\MySql;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\IntegerType;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Dialect\Dialect;
use IsmailElbery\MigrationDataCheck\Environment\StrictModeEstimator;
use IsmailElbery\MigrationDataCheck\Inspection\InspectionFailure;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use Throwable;

/** MySQL 8.0+ with InnoDB. MariaDB is refused. */
final class MySqlDialect implements Dialect
{
    /** Existing column types a unique or primary key is checked on. */
    private const INDEXABLE = [
        'varchar', 'char', 'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal',
        'date', 'datetime', 'timestamp', 'time', 'year', 'enum', 'binary', 'varbinary',
    ];

    public function driver(): string
    {
        return 'mysql';
    }

    public function label(): string
    {
        return 'MySQL';
    }

    public function migrationMode(array $config): array
    {
        $mode = (new StrictModeEstimator)->estimate($config);

        return [$mode, [
            'migration_strict_mode' => $mode->value,
            'mode_source' => $mode === StrictMode::Unknown ? 'unknown' : 'configuration',
        ]];
    }

    public function setUpSession(Connection $db, int $maxExecutionTimeMs, int $lockWaitTimeout): array
    {
        $version = (string) $db->selectOne('SELECT VERSION() AS v')->v;
        $environment = ['mysql_version' => $version];

        if (str_contains(strtolower($version), 'mariadb') || version_compare($version, '8.0.0', '<')) {
            throw new InspectionFailure('UNSUPPORTED_SERVER', $environment);
        }

        $db->unprepared('SET SESSION max_execution_time = '.$maxExecutionTimeMs);
        $db->unprepared('SET SESSION lock_wait_timeout = '.$lockWaitTimeout);
        $db->unprepared('SET SESSION group_concat_max_len = 1048576');

        return $environment + $this->replicaLag($db);
    }

    public function metadata(Connection $db): MetadataReader
    {
        return new MySqlMetadataReader($db);
    }

    public function beginSnapshot(Connection $db): string
    {
        // unprepared(): MySQL does not accept every transaction statement
        // through the prepared-statement protocol Laravel's MySQL driver uses.
        $db->unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->unprepared('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');

        return 'repeatable-read, read-only';
    }

    public function rollback(Connection $db): void
    {
        $db->unprepared('ROLLBACK');
    }

    /** MySQL error numbers are not secret, so they give precise, safe codes. */
    public function errorCode(Throwable $e): ?string
    {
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
            default => null,
        };
    }

    public function unsupportedTable(TableMetadata $table): ?string
    {
        return match (true) {
            $table->tableType !== 'BASE TABLE' => 'not_base_table',
            strcasecmp($table->engine, 'InnoDB') !== 0 => 'not_innodb',
            default => null,
        };
    }

    /**
     * MySQL compiles change() to MODIFY with the full definition: whatever
     * the chain does not restate is lost. A nullable column without
     * nullable() is DC002's job.
     */
    public function attributesDroppedBy(ColumnChange $change, ColumnMetadata $column): array
    {
        $dropped = [];

        if ($column->hasDefault && ! $change->restates('default')) {
            $dropped[] = 'default';
        }

        if ($column->hasComment && ! $change->restates('comment')) {
            $dropped[] = 'comment';
        }

        if ($column->autoIncrement && ! $change->autoIncrement) {
            $dropped[] = 'auto_increment';
        }

        if (($change->isInteger() || $change->type === 'decimal') && $column->unsigned && ! $change->unsigned) {
            $dropped[] = 'unsigned';
        }

        if (! $change->restates('charset') && $column->charset !== null && $column->charset !== $column->table->charset) {
            $dropped[] = 'charset';
        }

        if (! $change->restates('collation') && $column->collation !== null) {
            // CHARACTER SET x without COLLATE selects x's default collation, not the table's.
            $revertsTo = $change->restates('charset') ? null : $column->table->collation;
            $changes = $revertsTo === null ? ! $column->collationIsCharsetDefault : $column->collation !== $revertsTo;

            if ($changes) {
                $dropped[] = 'collation';
            }
        }

        return $dropped;
    }

    /** TEXT to VARCHAR is a type conversion with its own row-size rules: not analyzed. */
    public function resizableString(ColumnMetadata $column): bool
    {
        return $column->type === 'varchar';
    }

    public function indexable(ColumnMetadata $column): bool
    {
        return in_array($column->type, self::INDEXABLE, true);
    }

    public function integerTarget(ColumnChange $change): array
    {
        return [IntegerType::fromBlueprint($change->type)[0], $change->unsigned];
    }

    public function supportsEnumChange(): bool
    {
        return true;
    }

    /**
     * MySQL requires integer keys of the same size and sign, and string keys
     * with the same character set and collation (error 3780).
     */
    public function foreignKeyTypesCompatible(ColumnMetadata $child, ColumnMetadata $parent): ?bool
    {
        $childInt = IntegerType::fromDataType($child->type);
        $parentInt = IntegerType::fromDataType($parent->type);

        if ($childInt !== null || $parentInt !== null) {
            return $childInt === $parentInt && $child->unsigned === $parent->unsigned;
        }

        $strings = ['char', 'varchar'];
        if (in_array($child->type, $strings, true) && in_array($parent->type, $strings, true)) {
            return $child->charset === $parent->charset && $child->collation === $parent->collation;
        }

        return $child->columnType === $parent->columnType ? true : null;
    }

    public function addedColumn(AddColumn $add, TableMetadata $table): ?ColumnMetadata
    {
        [$type, $unsigned] = match ($add->type) {
            'foreignId', 'unsignedBigInteger' => ['bigint', true],
            'bigInteger' => ['bigint', false],
            'unsignedInteger' => ['int', true],
            'integer' => ['int', false],
            'foreignUuid', 'uuid' => ['char', false],
            'foreignUlid', 'ulid' => ['char', false],
            default => [null, false],
        };

        if ($type === null) {
            return null;
        }

        $string = $type === 'char';

        return new ColumnMetadata(
            $type, null, $add->nullable,
            $string ? $table->charset : null, $string ? $table->collation : null, false,
            $add->hasDefault, false, false, $table,
            $type.($unsigned ? ' unsigned' : ''), $unsigned, false,
        );
    }

    /** Measured on MySQL 8.4 in strict mode (see the v0.2 plan's spike results). */
    public function implicitFill(AddColumn $add): ?array
    {
        $integers = array_merge(IntegerType::blueprintMethods(), ['foreignId', 'boolean']);

        return match (true) {
            in_array($add->type, ['date', 'dateTime', 'dateTimeTz'], true) => ['fails'],
            in_array($add->type, ['timestamp', 'timestampTz'], true) => ['zero_timestamp'],
            in_array($add->type, $integers, true) => ['implicit', 0, '0'],
            in_array($add->type, ['decimal', 'float', 'double'], true) => ['implicit', 0, '0'],
            in_array($add->type, ['string', 'char', 'text', 'tinyText', 'mediumText', 'longText', 'uuid', 'ulid', 'foreignUuid', 'foreignUlid', 'ipAddress', 'macAddress'], true) => ['implicit', '', 'empty string'],
            in_array($add->type, ['json', 'jsonb'], true) => ['implicit', null, 'JSON null'],
            $add->type === 'enum' => ['implicit', null, 'first enum value'],
            default => null,
        };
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
}
