<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

/**
 * A foreign key, matched by its columns and what they reference. The
 * actions are lowercase SQL: "cascade", "set null", "restrict", "no action",
 * "set default".
 */
final readonly class ForeignKeySchema
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $parentColumns
     */
    public function __construct(
        public string $name,
        public array $columns,
        public string $parentTable,
        public array $parentColumns,
        public string $onDelete = 'no action',
        public string $onUpdate = 'no action',
    ) {}

    public function signature(): string
    {
        return strtolower(implode(',', $this->columns).'>'.$this->parentTable.'('.implode(',', $this->parentColumns).')');
    }
}
