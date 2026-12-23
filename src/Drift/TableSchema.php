<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

final readonly class TableSchema
{
    /** @var array<string, ColumnSchema> lowercase name => column, in catalog order */
    public array $columns;

    /**
     * @param  list<ColumnSchema>  $columns
     * @param  list<IndexSchema>  $indexes
     * @param  list<ForeignKeySchema>  $foreignKeys
     * @param  array<string, string|null>  $attributes  server-specific table attributes compared as-is,
     *                                                  e.g. MySQL engine and collation
     */
    public function __construct(
        public string $name,
        array $columns,
        public array $indexes = [],
        public array $foreignKeys = [],
        public array $attributes = [],
    ) {
        $keyed = [];
        foreach ($columns as $column) {
            $keyed[strtolower($column->name)] = $column;
        }
        $this->columns = $keyed;
    }
}
