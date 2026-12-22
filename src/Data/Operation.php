<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * One supported statement found in up(). Findings use the table, the column
 * and the line; each subclass carries what its rules need.
 */
abstract readonly class Operation
{
    public function __construct(
        public string $table,
        public string $column,
        public string $file,
        public int $line,
    ) {}
}
