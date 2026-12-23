<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

/**
 * An index, matched by structure: kind and column list. Two indexes that
 * differ only by name are the same index. An expression part is "".
 */
final readonly class IndexSchema
{
    /** @param  list<string>  $columns */
    public function __construct(
        public string $name,
        public array $columns,
        public bool $unique,
        public bool $primary = false,
    ) {}

    public function kind(): string
    {
        return match (true) {
            $this->primary => 'primary',
            $this->unique => 'unique',
            default => 'index',
        };
    }

    public function signature(): string
    {
        return $this->kind().'('.strtolower(implode(',', $this->columns)).')';
    }
}
