<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Read-only probes. Each answers yes or no with LIMIT 1 and never fetches a
 * row value. Table and column names must already be validated against
 * metadata; the query builder quotes them. Values from the migration code
 * (lengths, bounds, enum lists) are bound, never interpolated.
 */
final class Probes
{
    /** @param  string|list<string>  $columns  rows with a NULL in any column never collide */
    public function hasDuplicates(Connection $db, string $table, string|array $columns): bool
    {
        $columns = (array) $columns;
        $query = $this->probe($db, $table);

        foreach ($columns as $column) {
            $query->whereNotNull($column);
        }

        return $query->groupBy($columns)->havingRaw('COUNT(*) > 1')->limit(1)->first() !== null;
    }

    /** @param  string|list<string>  $columns  true when any column is NULL in any row */
    public function hasNulls(Connection $db, string $table, string|array $columns): bool
    {
        return $this->probe($db, $table)
            ->where(function (Builder $q) use ($columns) {
                foreach ((array) $columns as $column) {
                    $q->orWhereNull($column);
                }
            })
            ->limit(1)
            ->first() !== null;
    }

    /** Non-space content longer than the new limit: fails in strict mode. */
    public function exceedsLength(Connection $db, string $table, string $column, int $length): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);

        return $this->probe($db, $table)
            ->whereRaw("CHAR_LENGTH(TRIM(TRAILING ' ' FROM {$col})) > ?", [$length])
            ->limit(1)
            ->first() !== null;
    }

    /** Only trailing spaces exceed the limit: MySQL trims them with a warning, even in strict mode. */
    public function exceedsLengthWithSpaces(Connection $db, string $table, string $column, int $length): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);

        return $this->probe($db, $table)
            ->whereRaw("CHAR_LENGTH({$col}) > ?", [$length])
            ->limit(1)
            ->first() !== null;
    }

    /** Values below $min or above $max. Bounds are decimal strings. */
    public function outOfRange(Connection $db, string $table, string $column, string $min, string $max): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);

        return $this->probe($db, $table)
            ->whereRaw("({$col} < CAST(? AS DECIMAL(20)) OR {$col} > CAST(? AS DECIMAL(20)))", [$min, $max])
            ->limit(1)
            ->first() !== null;
    }

    /**
     * Values whose integer part, after rounding to $scale places as the
     * server does, reaches 10^(precision - scale). Both numbers come from
     * integer literals in the migration and are validated by the parser.
     */
    public function decimalOverflows(Connection $db, string $table, string $column, int $precision, int $scale): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);
        $limit = '1'.str_repeat('0', $precision - $scale);

        return $this->probe($db, $table)
            ->whereRaw(sprintf('ABS(ROUND(%s, %d)) >= %s', $col, $scale, $limit))
            ->limit(1)
            ->first() !== null;
    }

    /** Values with more than $scale decimal places: rounded without an error. */
    public function decimalRounds(Connection $db, string $table, string $column, int $scale): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);

        return $this->probe($db, $table)
            ->whereRaw(sprintf('%s <> ROUND(%s, %d)', $col, $col, $scale))
            ->limit(1)
            ->first() !== null;
    }

    /**
     * Values that match no allowed value even under the column's collation
     * with trailing spaces removed: MySQL refuses the conversion.
     *
     * @param  list<string>  $allowed
     */
    public function notInEnum(Connection $db, string $table, string $column, array $allowed): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);
        $in = implode(', ', array_fill(0, count($allowed), '?'));

        return $this->probe($db, $table)
            ->whereNotNull($column)
            ->whereRaw("TRIM(TRAILING ' ' FROM {$col}) NOT IN ({$in})", $allowed)
            ->limit(1)
            ->first() !== null;
    }

    /**
     * Values that are not byte-for-byte an allowed value: MySQL rewrites
     * them to the listed spelling. Run only after notInEnum() found nothing.
     *
     * @param  list<string>  $allowed
     */
    public function notExactlyInEnum(Connection $db, string $table, string $column, array $allowed): bool
    {
        $col = $db->getQueryGrammar()->wrap($column);
        $in = implode(', ', array_fill(0, count($allowed), 'CAST(? AS BINARY)'));

        return $this->probe($db, $table)
            ->whereNotNull($column)
            ->whereRaw("CAST({$col} AS BINARY) NOT IN ({$in})", $allowed)
            ->limit(1)
            ->first() !== null;
    }

    /** At least $count rows. */
    public function hasRows(Connection $db, string $table, int $count = 1): bool
    {
        return $this->probe($db, $table)->offset($count - 1)->limit(1)->first() !== null;
    }

    /**
     * Child rows whose non-NULL key has no parent row. A row with a NULL in
     * any key column is never checked by a foreign key.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $parentColumns
     */
    public function hasOrphans(Connection $db, string $table, array $columns, string $parent, array $parentColumns): bool
    {
        $query = $db->table($table.' as c')->selectRaw('1 AS conflict');

        foreach ($columns as $column) {
            $query->whereNotNull('c.'.$column);
        }

        return $query
            ->whereNotExists(function (Builder $q) use ($columns, $parent, $parentColumns) {
                $q->selectRaw('1')->from($parent.' as p');
                foreach ($parentColumns as $i => $parentColumn) {
                    $q->whereColumn('p.'.$parentColumn, '=', 'c.'.$columns[$i]);
                }
            })
            ->limit(1)
            ->first() !== null;
    }

    /** Rows where every one of the columns is non-NULL: keys a foreign key would check. */
    public function hasNonNull(Connection $db, string $table, array $columns): bool
    {
        $query = $this->probe($db, $table);

        foreach ($columns as $column) {
            $query->whereNotNull($column);
        }

        return $query->limit(1)->first() !== null;
    }

    /** Whether the parent has a row with this key: the value new rows would get. */
    public function parentHasKey(Connection $db, string $parent, string $column, string|int $value): bool
    {
        return $this->probe($db, $parent)->where($column, $value)->limit(1)->first() !== null;
    }

    private function probe(Connection $db, string $table): Builder
    {
        return $db->table($table)->selectRaw('1 AS conflict');
    }
}
