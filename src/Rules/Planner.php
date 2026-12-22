<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\Operation;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;
use IsmailElbery\MigrationDataCheck\Inspection\Check;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use IsmailElbery\MigrationDataCheck\Inspection\Plan;

/**
 * Turns supported operations into checks, using metadata read before the
 * snapshot. Operations the metadata does not support become REVIEW findings.
 *
 * Logical checks per operation:
 *   unique                 DC001
 *   string(...)->change()  DC002 (target NOT NULL), DC003 (shorter length), DC004 (always)
 */
final class Planner
{
    public function __construct(private readonly Probes $probes = new Probes) {}

    /** @param  list<Operation>  $operations */
    public function plan(array $operations, MetadataReader $reader, StrictMode $mode): Plan
    {
        $checks = $findings = $tables = [];
        $skipped = 0;

        foreach ($operations as $op) {
            [$column, $reason] = $this->resolve($op, $reader);

            if ($reason !== null) {
                $findings[] = Findings::unsupportedSchema($reason, $op);
                $skipped++;

                continue;
            }

            $tables[$op->table] = $op->table;

            if ($op->kind === Operation::UNIQUE) {
                $checks[] = $this->uniqueCheck($op, $column);

                continue;
            }

            $converts = ($op->restates('charset') && strcasecmp((string) $op->modifiers['charset'], (string) $column->charset) !== 0)
                || ($op->restates('collation') && strcasecmp((string) $op->modifiers['collation'], (string) $column->collation) !== 0);

            if ($converts) {
                $findings[] = Findings::unsupportedSchema('charset_conversion', $op);
                $skipped++;

                continue;
            }

            if (! $op->nullable) {
                $checks[] = $this->notNullCheck($op, $column, $mode);
            }

            if ($column->length !== null && $op->length < $column->length) {
                $checks[] = $this->lengthCheck($op, $mode);
            }

            $checks[] = $this->attributesCheck($op, $column);
        }

        return new Plan($checks, $findings, array_values($tables), $skipped);
    }

    /** @return array{0: ?ColumnMetadata, 1: ?string} */
    private function resolve(Operation $op, MetadataReader $reader): array
    {
        if (! MetadataReader::validIdentifier($op->table) || ! MetadataReader::validIdentifier($op->column)) {
            return [null, 'invalid_identifier'];
        }

        $table = $reader->table($op->table);

        if ($table === null) {
            return [null, 'missing_table'];
        }

        if ($table->tableType !== 'BASE TABLE') {
            return [null, 'not_base_table'];
        }

        if (strcasecmp($table->engine, 'InnoDB') !== 0) {
            return [null, 'not_innodb'];
        }

        $column = $reader->column($op->table, $op->column, $table);

        return match (true) {
            $column === null => [null, 'missing_column'],
            $column->isGenerated => [null, 'generated_column'],
            $column->type !== 'varchar' => [null, 'unsupported_type'],
            default => [$column, null],
        };
    }

    private function uniqueCheck(Operation $op, ColumnMetadata $column): Check
    {
        return new Check(Rule::UniqueDuplicate->value, $op->line, fn (Connection $db) => $this->probes->hasDuplicates($db, $op->table, $op->column)
            ? [Findings::duplicate($op, $column->collation)]
            : []);
    }

    private function notNullCheck(Operation $op, ColumnMetadata $column, StrictMode $mode): Check
    {
        return new Check(Rule::NotNullViolation->value, $op->line, fn (Connection $db) =>
            // A column that is already NOT NULL cannot hold NULL rows: no query needed.
            $column->nullable && $this->probes->hasNulls($db, $op->table, $op->column)
                ? [Findings::nulls($op, $mode)]
                : []);
    }

    private function lengthCheck(Operation $op, StrictMode $mode): Check
    {
        return new Check(Rule::VarcharTruncation->value, $op->line, function (Connection $db) use ($op, $mode) {
            if ($this->probes->exceedsLength($db, $op->table, $op->column, $op->length)) {
                return [Findings::truncation($op, $op->length, $mode)];
            }

            return $this->probes->exceedsLengthWithSpaces($db, $op->table, $op->column, $op->length)
                ? [Findings::trailingSpaces($op, $op->length)]
                : [];
        });
    }

    /**
     * change() rewrites the whole column definition: whatever the chain does
     * not restate is lost. A nullable column without nullable() is DC002's job.
     */
    private function attributesCheck(Operation $op, ColumnMetadata $column): Check
    {
        $dropped = [];

        if ($column->hasDefault && ! $op->restates('default')) {
            $dropped[] = 'default';
        }

        if ($column->hasComment && ! $op->restates('comment')) {
            $dropped[] = 'comment';
        }

        if (! $op->restates('charset') && $column->charset !== null && $column->charset !== $column->table->charset) {
            $dropped[] = 'charset';
        }

        if (! $op->restates('collation') && $column->collation !== null) {
            // CHARACTER SET x without COLLATE selects x's default collation, not the table's.
            $revertsTo = $op->restates('charset') ? null : $column->table->collation;
            $changes = $revertsTo === null ? ! $column->collationIsCharsetDefault : $column->collation !== $revertsTo;

            if ($changes) {
                $dropped[] = 'collation';
            }
        }

        return new Check(Rule::ChangeDropsAttributes->value, $op->line, fn () => $dropped === []
            ? []
            : [Findings::dropsAttributes($op, $dropped)]);
    }
}
