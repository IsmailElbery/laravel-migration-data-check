<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use Illuminate\Database\Connection;

/**
 * Read-only probes. Each answers yes or no with LIMIT 1 and never fetches a
 * row value. Table and column names must already be validated against
 * metadata; the query builder quotes them.
 */
final class Probes
{
    public function hasDuplicates(Connection $db, string $table, string $column): bool
    {
        return $db->table($table)
            ->selectRaw('1 AS conflict')
            ->whereNotNull($column)
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->first() !== null;
    }

    public function hasNulls(Connection $db, string $table, string $column): bool
    {
        return $db->table($table)
            ->selectRaw('1 AS conflict')
            ->whereNull($column)
            ->limit(1)
            ->first() !== null;
    }

    /** Non-space content longer than the new limit: fails in strict mode. */
    public function exceedsLength(Connection $db, string $table, string $column, int $length): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);

        return $db->table($table)
            ->selectRaw('1 AS conflict')
            ->whereRaw("CHAR_LENGTH(TRIM(TRAILING ' ' FROM {$col})) > ?", [$length])
            ->limit(1)
            ->first() !== null;
    }

    /** Only trailing spaces exceed the limit: MySQL trims them with a warning, even in strict mode. */
    public function exceedsLengthWithSpaces(Connection $db, string $table, string $column, int $length): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);

        return $db->table($table)
            ->selectRaw('1 AS conflict')
            ->whereRaw("CHAR_LENGTH({$col}) > ?", [$length])
            ->limit(1)
            ->first() !== null;
    }
}
