<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * A new column on an existing table, e.g. $table->string('slug')->unique()
 * or $table->foreignId('team_id')->constrained().
 */
final readonly class AddColumn extends Operation
{
    /**
     * @param  string  $type  the Blueprint method, e.g. "string", "foreignId", "dateTime"
     * @param  bool  $hasDefault  default() or useCurrent() is in the chain
     * @param  string|int|float|bool|null  $default  the literal default, from the migration code
     * @param  array{0: string, 1: string}|null  $references  [parent table, parent column] for constrained()
     */
    public function __construct(
        string $table,
        string $column,
        string $file,
        int $line,
        public string $type,
        public bool $nullable,
        public bool $hasDefault,
        public string|int|float|bool|null $default,
        public bool $unique,
        public ?array $references,
    ) {
        parent::__construct($table, $column, $file, $line);
    }
}
