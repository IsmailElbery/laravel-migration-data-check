<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/** $table->foreign('a')->references('id')->on('parents') on existing columns. */
final readonly class ForeignKey extends Operation
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $parentColumns
     */
    public function __construct(
        string $table,
        public array $columns,
        public string $parentTable,
        public array $parentColumns,
        string $file,
        int $line,
    ) {
        parent::__construct($table, implode(', ', $columns), $file, $line);
    }
}
