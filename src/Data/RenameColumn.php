<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * $table->renameColumn('from', 'to'). The data does not change; the column
 * must exist and the new name must be free. column is the old name.
 */
final readonly class RenameColumn extends Operation
{
    public function __construct(string $table, string $from, public string $to, string $file, int $line)
    {
        parent::__construct($table, $from, $file, $line);
    }
}
