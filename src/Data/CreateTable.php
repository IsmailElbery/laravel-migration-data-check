<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * Schema::create('table', ...). A new table holds no existing rows; the
 * only data-independent failure is a table that already exists.
 */
final readonly class CreateTable extends Operation
{
    public function __construct(string $table, string $file, int $line)
    {
        parent::__construct($table, '', $file, $line);
    }
}
