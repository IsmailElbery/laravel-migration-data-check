<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Drift\Schema;

/**
 * Reads catalog facts with names bound as values. Returns facts as booleans
 * (has a default, has a comment), never the stored values.
 */
interface MetadataReader
{
    public function table(string $table): ?TableMetadata;

    public function column(string $table, string $column, TableMetadata $tableMetadata): ?ColumnMetadata;

    /**
     * The table's indexes: names are not returned, only their shape.
     *
     * @return list<array{primary: bool, unique: bool, columns: list<string>}>
     */
    public function indexes(string $table): array;

    /** Whether a foreign key must reference a primary or unique key exactly. */
    public function requiresUniqueParentKey(): bool;

    public function migrationRecorded(string $migrationsTable, string $migration): bool;

    /**
     * Names already recorded in the migrations table; empty when the table
     * does not exist.
     *
     * @return list<string>
     */
    public function ranMigrations(string $migrationsTable): array;

    /**
     * A hash of the metadata the checks depend on, computed by the server.
     *
     * @param  list<string>  $tables
     */
    public function fingerprint(array $tables): string;

    /**
     * Every base table of the inspected schema, with its columns, indexes
     * and foreign keys, for migration:drift. Catalog only: no row, default
     * value or comment is read.
     */
    public function schema(): Schema;
}
