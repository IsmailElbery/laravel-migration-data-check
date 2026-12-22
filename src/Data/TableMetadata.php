<?php

namespace IsmailElbery\MigrationDataCheck\Data;

final readonly class TableMetadata
{
    public function __construct(
        public string $engine,
        public string $tableType,
        public string $collation,
        public string $charset,
    ) {}
}
