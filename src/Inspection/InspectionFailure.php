<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

/**
 * Internal: a failure that already carries its fixed error code.
 */
final class InspectionFailure extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
