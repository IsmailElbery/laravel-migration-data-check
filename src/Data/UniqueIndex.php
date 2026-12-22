<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * $table->unique('column'), unique(['a', 'b']), or primary(...) on existing
 * columns. A primary key is also unique, and makes its columns NOT NULL.
 */
final readonly class UniqueIndex extends Operation
{
    /** @param  list<string>  $columns */
    public function __construct(string $table, public array $columns, string $file, int $line, public bool $primary = false)
    {
        parent::__construct($table, implode(', ', $columns), $file, $line);
    }
}
