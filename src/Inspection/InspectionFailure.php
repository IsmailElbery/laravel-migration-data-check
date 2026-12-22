<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

/**
 * Internal: a failure that already carries its fixed error code.
 */
final class InspectionFailure extends \RuntimeException
{
    /** @param  array<string, string|int|null>  $environment  environment facts gathered before the failure */
    public function __construct(public readonly string $errorCode, public readonly array $environment = [])
    {
        parent::__construct($errorCode);
    }
}
