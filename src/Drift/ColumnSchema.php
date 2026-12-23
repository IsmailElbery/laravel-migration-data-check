<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

/**
 * One column. $type is the full type as the server reports it (MySQL
 * COLUMN_TYPE such as "bigint unsigned", PostgreSQL format_type() such as
 * "character varying(20)"): schema, not data, so it may be reported.
 * Whether a default exists is compared; its value is never read.
 */
final readonly class ColumnSchema
{
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public bool $hasDefault = false,
        public bool $autoIncrement = false,
        public bool $generated = false,
        public bool $onUpdate = false,
        public ?string $charset = null,
        public ?string $collation = null,
    ) {}
}
