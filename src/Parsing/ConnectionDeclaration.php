<?php

namespace IsmailElbery\MigrationDataCheck\Parsing;

/**
 * A connection the migration names: a `protected $connection` property or a
 * Schema::connection(...) call. A null name means it is not a literal.
 */
final readonly class ConnectionDeclaration
{
    public function __construct(
        public ?string $name,
        public int $line,
    ) {}
}
