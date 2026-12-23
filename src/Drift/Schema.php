<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

/**
 * A database's structure as read from its catalog: names, types and flags
 * only. No default value, comment or row ever enters it.
 *
 * Keys are lowercase names, so comparison does not depend on case. The
 * objects keep the names as the catalog spells them, for reports.
 */
final readonly class Schema
{
    /** @param  array<string, TableSchema>  $tables  lowercase name => table */
    public function __construct(public array $tables) {}

    /** @param  list<TableSchema>  $tables */
    public static function of(array $tables): self
    {
        $keyed = [];
        foreach ($tables as $table) {
            $keyed[strtolower($table->name)] = $table;
        }
        ksort($keyed);

        return new self($keyed);
    }
}
