<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * One supported statement found in up().
 */
final readonly class Operation
{
    public const UNIQUE = 'unique';

    public const STRING_CHANGE = 'string_change';

    /**
     * @param  bool  $nullable  The column's nullability after the change (no nullable() means NOT NULL).
     * @param  array<string, string|int|float|bool|null>  $modifiers  Restated modifiers. A key is
     *                                                                present only when the chain restates it.
     */
    public function __construct(
        public string $kind,
        public string $table,
        public string $column,
        public string $file,
        public int $line,
        public ?int $length,
        public bool $nullable,
        public array $modifiers,
    ) {}

    public function restates(string $modifier): bool
    {
        return array_key_exists($modifier, $this->modifiers);
    }
}
