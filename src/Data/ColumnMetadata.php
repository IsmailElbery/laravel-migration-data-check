<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * Facts about an existing column. Holds booleans such as hasDefault, never
 * the default value or any other value stored in the table.
 */
final readonly class ColumnMetadata
{
    public function __construct(
        public string $type,
        public ?int $length,
        public bool $nullable,
        public ?string $charset,
        public ?string $collation,
        public bool $collationIsCharsetDefault,
        public bool $hasDefault,
        public bool $hasComment,
        public bool $isGenerated,
        public TableMetadata $table,
        public string $columnType = '',
        public bool $unsigned = false,
        public bool $autoIncrement = false,
        public ?int $precision = null,
        public ?int $scale = null,
    ) {}
}
