<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\Operation;

/**
 * Internal: the planner cannot check an operation. Carries the REVIEW
 * finding that explains why.
 */
final class Skip extends \RuntimeException
{
    public function __construct(public readonly Finding $finding)
    {
        parent::__construct($finding->reason ?? 'skip');
    }

    public static function schema(string $reason, Operation $op): self
    {
        return new self(Findings::unsupportedSchema($reason, $op));
    }
}
