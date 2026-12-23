<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

use IsmailElbery\MigrationDataCheck\Data\InspectionError;

/** One connection's catalog and migration history, read for migration:drift. */
final readonly class SchemaRead
{
    /**
     * @param  Schema|null  $schema  null when the read failed
     * @param  list<string>  $migrations  names in the migrations table
     * @param  array<string, string|int|null>  $environment
     * @param  list<InspectionError>  $errors
     */
    public function __construct(
        public ?Schema $schema,
        public array $migrations,
        public array $environment,
        public array $errors,
    ) {}
}
