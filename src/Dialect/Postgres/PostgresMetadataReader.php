<?php

namespace IsmailElbery\MigrationDataCheck\Dialect\Postgres;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Drift\ColumnSchema;
use IsmailElbery\MigrationDataCheck\Drift\ForeignKeySchema;
use IsmailElbery\MigrationDataCheck\Drift\IndexSchema;
use IsmailElbery\MigrationDataCheck\Drift\Schema;
use IsmailElbery\MigrationDataCheck\Drift\TableSchema;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;

/**
 * Reads pg_catalog. Tables resolve through the connection's search_path,
 * like the migration's unqualified names; names are bound, never quoted by
 * hand (quote_ident runs on the server).
 */
final class PostgresMetadataReader implements MetadataReader
{
    /** Server type names normalized to the names the rules use. */
    private const TYPES = [
        'int2' => 'smallint', 'int4' => 'int', 'int8' => 'bigint',
        'varchar' => 'varchar', 'bpchar' => 'char', 'text' => 'text',
        'numeric' => 'decimal', 'bool' => 'boolean',
        'float4' => 'real', 'float8' => 'double',
    ];

    private const RELATION = 'to_regclass(quote_ident(?))';

    /** @var array<string, TableMetadata|null> */
    private array $tables = [];

    public function __construct(private readonly Connection $db) {}

    public function table(string $table): ?TableMetadata
    {
        if (array_key_exists($table, $this->tables)) {
            return $this->tables[$table];
        }

        $row = $this->db->selectOne(
            'SELECT c.relkind AS kind FROM pg_class c WHERE c.oid = '.self::RELATION,
            [$table],
        );

        return $this->tables[$table] = $row === null ? null : new TableMetadata(
            'postgres',
            // Ordinary and partitioned tables hold rows; views, materialized views and foreign tables are refused.
            in_array($row->kind, ['r', 'p'], true) ? 'BASE TABLE' : 'VIEW',
            '',
            '',
        );
    }

    public function column(string $table, string $column, TableMetadata $tableMetadata): ?ColumnMetadata
    {
        $row = $this->db->selectOne(
            "SELECT t.typname AS type,
                    format_type(a.atttypid, a.atttypmod) AS column_type,
                    CASE WHEN t.typname IN ('varchar', 'bpchar') AND a.atttypmod > 4 THEN a.atttypmod - 4 END AS length,
                    CASE WHEN t.typname = 'numeric' AND a.atttypmod > 4 THEN ((a.atttypmod - 4) >> 16) & 65535 END AS numeric_precision,
                    CASE WHEN t.typname = 'numeric' AND a.atttypmod > 4 THEN (a.atttypmod - 4) & 65535 END AS numeric_scale,
                    NOT a.attnotnull AS nullable,
                    d.adbin IS NOT NULL AS has_default,
                    COALESCE(col_description(a.attrelid, a.attnum), '') <> '' AS has_comment,
                    a.attgenerated <> '' AS is_generated,
                    a.attidentity <> '' OR COALESCE(pg_get_expr(d.adbin, d.adrelid), '') LIKE 'nextval(%' AS auto_increment,
                    CASE WHEN a.attcollation <> 0 AND a.attcollation <> t.typcollation THEN co.collname END AS collation
             FROM pg_attribute a
             JOIN pg_type t ON t.oid = a.atttypid
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             LEFT JOIN pg_collation co ON co.oid = a.attcollation
             WHERE a.attrelid = ".self::RELATION.' AND a.attname = ? AND a.attnum > 0 AND NOT a.attisdropped',
            [$table, $column],
        );

        if ($row === null) {
            return null;
        }

        return new ColumnMetadata(
            self::TYPES[$row->type] ?? (string) $row->type,
            $row->length === null ? null : (int) $row->length,
            (bool) $row->nullable,
            null,
            $row->collation,
            false,
            (bool) $row->has_default,
            (bool) $row->has_comment,
            (bool) $row->is_generated,
            $tableMetadata,
            (string) $row->column_type,
            false,
            (bool) $row->auto_increment,
            // numeric without (p, s) is unbounded: both stay null.
            $row->numeric_precision === null ? null : (int) $row->numeric_precision,
            $row->numeric_scale === null ? null : (int) $row->numeric_scale,
        );
    }

    /**
     * Key columns only (INCLUDE columns are not part of the key). A partial,
     * expression or deferrable index cannot back a foreign key, so it does
     * not count as unique here.
     */
    public function indexes(string $table): array
    {
        $rows = $this->db->select(
            'SELECT ic.relname AS name, i.indisprimary AS is_primary,
                    i.indisunique AND i.indimmediate AND i.indpred IS NULL AND i.indexprs IS NULL AS is_unique,
                    a.attname AS col
             FROM pg_index i
             JOIN pg_class ic ON ic.oid = i.indexrelid
             CROSS JOIN LATERAL unnest(i.indkey::int2[]) WITH ORDINALITY AS k(attnum, ord)
             LEFT JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum AND k.attnum > 0
             WHERE i.indrelid = '.self::RELATION.' AND k.ord <= i.indnkeyatts
             ORDER BY ic.relname, k.ord',
            [$table],
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->name] ??= ['primary' => (bool) $row->is_primary, 'unique' => (bool) $row->is_unique, 'columns' => []];
            // An expression part has no column name.
            $indexes[$row->name]['columns'][] = (string) ($row->col ?? '');
        }

        return array_values($indexes);
    }

    /** Postgres always requires a unique or primary key on the referenced columns (42830). */
    public function requiresUniqueParentKey(): bool
    {
        return true;
    }

    public function migrationRecorded(string $migrationsTable, string $migration): bool
    {
        return $this->exists($migrationsTable)
            && $this->db->table($migrationsTable)->where('migration', $migration)->exists();
    }

    public function ranMigrations(string $migrationsTable): array
    {
        return $this->exists($migrationsTable)
            ? array_values(array_map('strval', $this->db->table($migrationsTable)->pluck('migration')->all()))
            : [];
    }

    /**
     * Every column definition of the given tables, hashed by the server.
     * relfilenode changes on TRUNCATE and on table rewrites, which a
     * repeatable-read snapshot would not notice: it would see the new, empty
     * file. Only the hash leaves the server.
     */
    public function fingerprint(array $tables): string
    {
        if ($tables === []) {
            return '';
        }

        $in = implode(', ', array_fill(0, count($tables), self::RELATION));

        $row = $this->db->selectOne(
            "SELECT md5(COALESCE(string_agg(concat_ws('|',
                        c.relname, c.relkind, c.relfilenode, a.attnum, a.attname,
                        format_type(a.atttypid, a.atttypmod), a.attnotnull,
                        COALESCE(pg_get_expr(d.adbin, d.adrelid), '<null>'), a.attcollation,
                        a.attidentity, a.attgenerated, COALESCE(col_description(c.oid, a.attnum), '')),
                     ',' ORDER BY c.relname, a.attnum), '')) AS h
             FROM pg_class c
             JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
             LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
             WHERE c.oid IN ({$in})",
            $tables,
        );

        return (string) $row->h;
    }

    private function exists(string $table): bool
    {
        return $this->db->selectOne('SELECT '.self::RELATION.' IS NOT NULL AS present', [$table])->present;
    }

    /** pg_constraint action codes. */
    private const ACTIONS = ['a' => 'no action', 'r' => 'restrict', 'c' => 'cascade', 'n' => 'set null', 'd' => 'set default'];

    /**
     * The first schema of the search_path (current_schema()): where the
     * migrations create their tables. Partitions are left out; their parent
     * is compared.
     */
    public function schema(): Schema
    {
        $tables = "SELECT c.oid FROM pg_class c
                   WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind IN ('r', 'p') AND NOT c.relispartition";

        $columns = $indexes = $fks = [];

        // The default expression is only tested (presence, sequence), never selected.
        // A sequence default is auto-increment, not a default, as on MySQL.
        foreach ($this->db->select(
            "SELECT c.relname AS t, a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type,
                    NOT a.attnotnull AS nullable,
                    d.adbin IS NOT NULL AND a.attgenerated = '' AND pg_get_expr(d.adbin, d.adrelid) NOT LIKE 'nextval(%' AS has_default,
                    a.attidentity <> '' OR COALESCE(pg_get_expr(d.adbin, d.adrelid), '') LIKE 'nextval(%' AS auto_increment,
                    a.attgenerated <> '' AS generated,
                    CASE WHEN a.attcollation <> 0 AND a.attcollation <> t.typcollation THEN co.collname END AS collation
             FROM pg_attribute a
             JOIN pg_class c ON c.oid = a.attrelid
             JOIN pg_type t ON t.oid = a.atttypid
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             LEFT JOIN pg_collation co ON co.oid = a.attcollation
             WHERE a.attrelid IN ({$tables}) AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY c.relname, a.attnum"
        ) as $row) {
            $columns[$row->t][] = new ColumnSchema(
                (string) $row->name, (string) $row->type, (bool) $row->nullable, (bool) $row->has_default,
                (bool) $row->auto_increment, (bool) $row->generated, false, null, $row->collation,
            );
        }

        foreach ($this->db->select(
            "SELECT c.relname AS t, ic.relname AS name, i.indisprimary AS is_primary, i.indisunique AS is_unique, a.attname AS col
             FROM pg_index i
             JOIN pg_class c ON c.oid = i.indrelid
             JOIN pg_class ic ON ic.oid = i.indexrelid
             CROSS JOIN LATERAL unnest(i.indkey::int2[]) WITH ORDINALITY AS k(attnum, ord)
             LEFT JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum AND k.attnum > 0
             WHERE i.indrelid IN ({$tables}) AND k.ord <= i.indnkeyatts
             ORDER BY c.relname, ic.relname, k.ord"
        ) as $row) {
            $indexes[$row->t][$row->name]['primary'] = (bool) $row->is_primary;
            $indexes[$row->t][$row->name]['unique'] = (bool) $row->is_unique;
            $indexes[$row->t][$row->name]['columns'][] = (string) ($row->col ?? '');
        }

        foreach ($this->db->select(
            "SELECT c.relname AS t, con.conname AS name, p.relname AS parent,
                    con.confdeltype AS on_delete, con.confupdtype AS on_update,
                    ca.attname AS col, pa.attname AS parent_col
             FROM pg_constraint con
             JOIN pg_class c ON c.oid = con.conrelid
             JOIN pg_class p ON p.oid = con.confrelid
             CROSS JOIN LATERAL unnest(con.conkey, con.confkey) WITH ORDINALITY AS k(attnum, parent_attnum, ord)
             JOIN pg_attribute ca ON ca.attrelid = con.conrelid AND ca.attnum = k.attnum
             JOIN pg_attribute pa ON pa.attrelid = con.confrelid AND pa.attnum = k.parent_attnum
             WHERE con.contype = 'f' AND con.conrelid IN ({$tables})
             ORDER BY c.relname, con.conname, k.ord"
        ) as $row) {
            $fk = &$fks[$row->t][$row->name];
            $fk['parent'] = (string) $row->parent;
            $fk['on_delete'] = self::ACTIONS[$row->on_delete] ?? 'no action';
            $fk['on_update'] = self::ACTIONS[$row->on_update] ?? 'no action';
            $fk['columns'][] = (string) $row->col;
            $fk['parent_columns'][] = (string) $row->parent_col;
            unset($fk);
        }

        $result = [];
        foreach ($this->db->select("SELECT c.relname AS t FROM pg_class c WHERE c.oid IN ({$tables})") as $row) {
            $t = $row->t;
            $result[] = new TableSchema(
                (string) $t,
                $columns[$t] ?? [],
                array_map(
                    fn (string $name, array $i) => new IndexSchema($name, $i['columns'], $i['unique'], $i['primary']),
                    array_keys($indexes[$t] ?? []), $indexes[$t] ?? [],
                ),
                array_map(
                    fn (string $name, array $f) => new ForeignKeySchema($name, $f['columns'], $f['parent'], $f['parent_columns'], $f['on_delete'], $f['on_update']),
                    array_keys($fks[$t] ?? []), $fks[$t] ?? [],
                ),
            );
        }

        return Schema::of($result);
    }
}
