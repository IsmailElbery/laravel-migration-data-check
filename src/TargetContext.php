<?php

namespace IsmailElbery\MigrationDataCheck;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;

/** The migration connection, as far as the checks need it. */
final readonly class TargetContext
{
    /**
     * @param  array<string, string|int|null>  $environment
     * @param  list<Finding>  $findings  DC100 when strict mode is not known to be on
     */
    public function __construct(
        public StrictMode $mode,
        public string $migrationsTable,
        public array $environment,
        public array $findings,
        public bool $prefixed,
    ) {}
}
