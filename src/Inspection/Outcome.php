<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;

final readonly class Outcome
{
    /**
     * @param  list<Finding>  $findings
     * @param  list<InspectionError>  $errors
     * @param  array<string, string|int|null>  $environment
     */
    public function __construct(
        public array $findings,
        public array $errors,
        public int $planned,
        public int $completed,
        public int $skipped,
        public int $queries,
        public bool $reliable,
        public bool $alreadyApplied,
        public array $environment,
    ) {}
}
