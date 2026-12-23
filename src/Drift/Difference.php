<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

/**
 * One difference between the inspected database ("actual") and the one
 * built from the migrations ("expected").
 *
 *   extra      only in the inspected database
 *   missing    only in the reference
 *   different  in both, with the listed attributes differing
 *
 * $details holds catalog facts only (types, collations, nullability, index
 * columns, actions): never a default value, a comment or a row.
 */
final readonly class Difference
{
    public const EXTRA = 'extra';

    public const MISSING = 'missing';

    public const DIFFERENT = 'different';

    /**
     * @param  'extra'|'missing'|'different'  $kind
     * @param  'table'|'column'|'index'|'foreign_key'  $object
     * @param  list<string>  $attributes  for "different": what differs
     * @param  array<string, array{actual: string|null, expected: string|null}>  $details
     */
    public function __construct(
        public string $kind,
        public string $object,
        public string $table,
        public ?string $name = null,
        public array $attributes = [],
        public array $details = [],
        public ?string $description = null,
    ) {}
}
