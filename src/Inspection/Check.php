<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

use Closure;
use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\Finding;

/**
 * One logical check, run inside the read-only snapshot.
 */
final readonly class Check
{
    /** @param  Closure(Connection): list<Finding>  $run */
    public function __construct(
        public string $rule,
        public ?int $line,
        private Closure $run,
        public ?string $file = null,
    ) {}

    /** @return list<Finding> */
    public function run(Connection $db): array
    {
        return ($this->run)($db);
    }
}
