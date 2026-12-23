<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/** $table-><type>('column', ...)->...->change() on an existing column. */
final readonly class ColumnChange extends Operation
{
    /**
     * @param  string  $type  the Blueprint method, e.g. "string", "integer", "unsignedBigInteger", "enum"
     * @param  bool  $nullable  the column's nullability after the change (no nullable() means NOT NULL)
     * @param  array<string, string|int|float|bool|null>  $modifiers  restated modifiers: a key is
     *                                                                present only when the chain restates it
     * @param  bool  $unsigned  integer types: unsigned after the change
     * @param  bool  $autoIncrement  integer types: AUTO_INCREMENT after the change
     * @param  list<string>  $allowed  enum: the allowed values, from the migration code
     * @param  int|null  $precision  decimal: total digits after the change
     * @param  int|null  $scale  decimal: digits after the decimal point after the change
     */
    public function __construct(
        string $table,
        string $column,
        string $file,
        int $line,
        public string $type,
        public ?int $length,
        public bool $nullable,
        public array $modifiers,
        public bool $unsigned = false,
        public bool $autoIncrement = false,
        public array $allowed = [],
        public ?int $precision = null,
        public ?int $scale = null,
    ) {
        parent::__construct($table, $column, $file, $line);
    }

    public function restates(string $modifier): bool
    {
        return array_key_exists($modifier, $this->modifiers);
    }

    public function isInteger(): bool
    {
        return IntegerType::fromBlueprint($this->type) !== null;
    }
}
