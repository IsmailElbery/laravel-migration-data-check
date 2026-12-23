<?php

namespace IsmailElbery\MigrationDataCheck\Dialect\MySql;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;

/**
 * Reads information_schema with names bound as values.
 */
final class MySqlMetadataReader implements MetadataReader
{
    /** @var array<string, TableMetadata|null> */
    private array $tables = [];

    public function __construct(private readonly Connection $db) {}

    public function table(string $table): ?TableMetadata
    {
        if (array_key_exists($table, $this->tables)) {
            return $this->tables[$table];
        }

        $row = $this->db->selectOne(
            'SELECT t.ENGINE AS engine, t.TABLE_TYPE AS table_type, t.TABLE_COLLATION AS collation,
                    a.CHARACTER_SET_NAME AS charset
             FROM information_schema.TABLES t
             LEFT JOIN information_schema.COLLATION_CHARACTER_SET_APPLICABILITY a
                    ON a.COLLATION_NAME = t.TABLE_COLLATION
             WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?',
            [$table],
        );

        return $this->tables[$table] = $row === null ? null : new TableMetadata(
            (string) $row->engine,
            (string) $row->table_type,
            (string) $row->collation,
            (string) $row->charset,
        );
    }

    public function column(string $table, string $column, TableMetadata $tableMetadata): ?ColumnMetadata
    {
        $row = $this->db->selectOne(
            "SELECT c.DATA_TYPE AS type,
                    c.CHARACTER_MAXIMUM_LENGTH AS length,
                    c.NUMERIC_PRECISION AS numeric_precision,
                    c.NUMERIC_SCALE AS numeric_scale,
                    c.IS_NULLABLE = 'YES' AS nullable,
                    c.COLUMN_DEFAULT IS NOT NULL AS has_default,
                    c.COLUMN_COMMENT <> '' AS has_comment,
                    c.CHARACTER_SET_NAME AS charset,
                    c.COLLATION_NAME AS collation,
                    c.COLUMN_TYPE AS column_type,
                    c.EXTRA LIKE '%auto_increment%' AS auto_increment,
                    (c.EXTRA LIKE '%VIRTUAL GENERATED%' OR c.EXTRA LIKE '%STORED GENERATED%') AS is_generated,
                    COALESCE((SELECT co.IS_DEFAULT = 'Yes' FROM information_schema.COLLATIONS co
                              WHERE co.COLLATION_NAME = c.COLLATION_NAME), 0) AS collation_is_default
             FROM information_schema.COLUMNS c
             WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = ? AND c.COLUMN_NAME = ?",
            [$table, $column],
        );

        if ($row === null) {
            return null;
        }

        return new ColumnMetadata(
            strtolower((string) $row->type),
            $row->length === null ? null : (int) $row->length,
            (bool) $row->nullable,
            $row->charset,
            $row->collation,
            (bool) $row->collation_is_default,
            (bool) $row->has_default,
            (bool) $row->has_comment,
            (bool) $row->is_generated,
            $tableMetadata,
            strtolower((string) $row->column_type),
            str_contains(strtolower((string) $row->column_type), 'unsigned'),
            (bool) $row->auto_increment,
            strtolower((string) $row->type) === 'decimal' && $row->numeric_precision !== null ? (int) $row->numeric_precision : null,
            strtolower((string) $row->type) === 'decimal' && $row->numeric_scale !== null ? (int) $row->numeric_scale : null,
        );
    }

    public function indexes(string $table): array
    {
        $rows = $this->db->select(
            'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS col
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table],
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->name] ??= ['primary' => $row->name === 'PRIMARY', 'unique' => (int) $row->non_unique === 0, 'columns' => []];
            // A functional index part has no column name.
            $indexes[$row->name]['columns'][] = (string) ($row->col ?? '');
        }

        return array_values($indexes);
    }

    /** MySQL 8.4 sets restrict_fk_on_non_standard_key ON by default; 8.0 has no such variable. */
    public function requiresUniqueParentKey(): bool
    {
        try {
            return (bool) $this->db->selectOne('SELECT @@SESSION.restrict_fk_on_non_standard_key AS v')->v;
        } catch (\Throwable) {
            return false;
        }
    }

    public function migrationRecorded(string $migrationsTable, string $migration): bool
    {
        $exists = $this->db->selectOne(
            'SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$migrationsTable],
        );

        return $exists !== null
            && $this->db->table($migrationsTable)->where('migration', $migration)->exists();
    }

    public function ranMigrations(string $migrationsTable): array
    {
        $exists = $this->db->selectOne(
            'SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$migrationsTable],
        );

        return $exists === null
            ? []
            : array_values(array_map('strval', $this->db->table($migrationsTable)->pluck('migration')->all()));
    }

    /**
     * Every column definition of the given tables, plus their engine and
     * collation, hashed by MySQL. Only the hash leaves the server.
     */
    public function fingerprint(array $tables): string
    {
        if ($tables === []) {
            return '';
        }

        $in = implode(',', array_fill(0, count($tables), '?'));

        $columns = $this->db->selectOne(
            "SELECT SHA2(COALESCE(GROUP_CONCAT(SHA2(CONCAT_WS('|',
                        TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE,
                        IFNULL(COLUMN_DEFAULT, '<null>'), IFNULL(CHARACTER_SET_NAME, ''),
                        IFNULL(COLLATION_NAME, ''), EXTRA, COLUMN_COMMENT), 256)
                     ORDER BY TABLE_NAME, ORDINAL_POSITION SEPARATOR ','), ''), 256) AS h
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in})",
            $tables,
        );

        $tablesHash = $this->db->selectOne(
            "SELECT SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS('|', TABLE_NAME, IFNULL(ENGINE, ''), IFNULL(TABLE_COLLATION, ''), TABLE_TYPE)
                     ORDER BY TABLE_NAME SEPARATOR ','), ''), 256) AS h
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in})",
            $tables,
        );

        return $columns->h.':'.$tablesHash->h;
    }
}
