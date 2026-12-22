<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

use IsmailElbery\MigrationDataCheck\Data\Finding;

/**
 * What to run inside the snapshot, decided from metadata read before it.
 */
final readonly class Plan
{
    /**
     * @param  list<Check>  $checks
     * @param  list<Finding>  $findings  REVIEW findings raised while planning
     * @param  list<string>  $tables  tables whose metadata is fingerprinted
     */
    public function __construct(
        public array $checks = [],
        public array $findings = [],
        public array $tables = [],
        public int $skipped = 0,
    ) {}
}
