<?php

namespace IsmailElbery\MigrationDataCheck\Dialect;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use Throwable;

/**
 * Everything that differs between database servers. The Inspector, the
 * Planner and the rules stay server-neutral.
 */
interface Dialect
{
    /** The Laravel connection driver this dialect serves, e.g. "mysql". */
    public function driver(): string;

    /**
     * Checks the server and applies the session limits. Throws
     * InspectionFailure('UNSUPPORTED_SERVER') for servers it cannot inspect.
     *
     * @return array<string, string|int|null> environment entries
     */
    public function setUpSession(Connection $db, int $maxExecutionTimeMs, int $lockWaitTimeout): array;

    public function metadata(Connection $db): MetadataReader;

    /**
     * Starts the read-only consistent snapshot.
     *
     * @return string the snapshot description reported in the environment
     */
    public function beginSnapshot(Connection $db): string;

    /** Ends the snapshot. Must be a no-op when none is open. */
    public function rollback(Connection $db): void;

    /** A precise error code from the server's error number, or null to fall back to the phase. */
    public function errorCode(Throwable $e): ?string;

    /** Why the checks cannot rely on this table, as a DC011 reason, or null. */
    public function unsupportedTable(TableMetadata $table): ?string;

    /**
     * Attributes the column has today that change() will silently drop.
     *
     * @return list<string>
     */
    public function attributesDroppedBy(ColumnChange $change, ColumnMetadata $column): array;

    /** Whether enum()->change() is analyzed on this server. */
    public function supportsEnumChange(): bool;

    /**
     * Whether a foreign key between these columns is accepted: true, false
     * (the server refuses it), or null when the rule is not known.
     */
    public function foreignKeyTypesCompatible(ColumnMetadata $child, ColumnMetadata $parent): ?bool;

    /**
     * The definition a new column will get, as far as foreign key rules
     * need it, or null when unknown.
     */
    public function addedColumn(AddColumn $add, TableMetadata $table): ?ColumnMetadata;

    /**
     * What existing rows get when a NOT NULL column without a default is
     * added: ['fails'], ['zero_timestamp'], ['implicit', key, description]
     * or null when unknown. key is the value a foreign key would see.
     *
     * @return array{0: string, 1?: string|int|null, 2?: string}|null
     */
    public function implicitFill(AddColumn $add): ?array;
}
