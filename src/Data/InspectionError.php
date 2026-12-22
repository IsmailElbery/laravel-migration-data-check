<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * A failure, reduced to a phase and a fixed code. It never holds a Throwable,
 * an exception message, SQL, bindings or credentials.
 */
final readonly class InspectionError
{
    public function __construct(
        public string $phase,
        public string $code,
        public ?string $rule = null,
        public ?int $line = null,
        public ?string $file = null,
    ) {}
}
