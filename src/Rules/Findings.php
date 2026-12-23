<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\UniqueIndex;
use IsmailElbery\MigrationDataCheck\Data\Operation;
use IsmailElbery\MigrationDataCheck\Data\Severity;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;

/**
 * Builds every finding from fixed text plus identifiers (table, column,
 * collation names). Never from a value stored in a row.
 */
final class Findings
{
    /** Fixed explanations for REVIEW reasons. */
    public const REASONS = [
        // DC010: syntax
        'raw_statement' => 'a statement outside Schema::table() was not analyzed; it may change the data the checks read',
        'control_flow' => 'conditionals and loops are not analyzed',
        'schema_operation' => 'this Schema operation is not analyzed',
        'dynamic_value' => 'a table, column or argument is not a literal',
        'unknown_receiver' => 'the call is not made on the Blueprint parameter',
        'unknown_method' => 'unknown Blueprint method (possibly a macro); it may change the data the checks read',
        'unsupported_change' => 'change() on this column type is not analyzed',
        'string_without_length' => 'string() without a literal length depends on Schema::defaultStringLength()',
        'unsupported_modifier' => 'a modifier in this change() chain is not analyzed',
        'computed_charset' => 'charset() or collation() is not a literal string',
        'unique_with_options' => 'unique indexes with an algorithm, a computed name or extra options are not analyzed',
        'index' => 'this index is not analyzed',
        'foreign_key' => 'foreign keys are not analyzed in this version',
        'convention_foreign_key' => 'foreignId()->constrained() infers the parent table from naming conventions',
        'new_column' => 'adding a column is not analyzed',
        'drop_or_rename' => 'drops and renames are not analyzed',
        'same_column_modified_twice' => 'several statements change this column; checks are deferred',
        'changed_by_earlier_migration' => 'an earlier pending migration changes this column, so the check would read a definition that will no longer exist',
        'unsupported_member' => 'this migration property or method (e.g. $withinTransaction, shouldRun()) is not analyzed',
        'unsupported_file' => 'the file is not a single anonymous Migration class',
        'no_up_method' => 'the migration has no up() method',
        'nothing_to_check' => 'up() contains no operation these checks cover',
        'file_not_analyzed' => 'another statement in this file was not analyzed, so no data was read for this operation',
        // DC011: schema
        'missing_table' => 'the table does not exist in the inspected database',
        'missing_column' => 'the column does not exist in the inspected database',
        'not_base_table' => 'the table is a view or another non-base table',
        'not_innodb' => 'the table is not InnoDB, so there is no snapshot guarantee',
        'generated_column' => 'generated columns are not analyzed',
        'unsupported_type' => 'the existing column type is not one this check supports',
        'charset_conversion' => 'the change converts the character set or collation, which is not analyzed',
        'column_exists' => 'the column already exists in the inspected database',
        'table_exists' => 'the table already exists in the inspected database',
        'primary_key_exists' => 'the table already has a primary key',
        'enum_not_supported' => 'enum() changes are not analyzed on this database (on PostgreSQL, Laravel compiles them to a statement the server rejects)',
        'parent_unknown' => 'the parent table or column could not be resolved',
        'invalid_identifier' => 'the table or column name is outside the supported ASCII pattern',
        'table_prefix' => 'connections with a table prefix are not supported',
        // DC012: connection
        'connection_mismatch' => 'the migration declares a connection other than --migration-connection',
        'computed_connection' => 'the migration connection is not a literal',
        'multiple_connections' => 'the migration uses more than one connection',
    ];

    public static function duplicate(Operation $op, ?string $collation): Finding
    {
        return self::make(
            Rule::UniqueDuplicate, Severity::Conflict, $op,
            $op instanceof UniqueIndex && count($op->columns) > 1
                ? sprintf('%s (%s) has duplicate combinations of values', $op->table, $op->column)
                : sprintf('%s.%s has duplicate values under %s', $op->table, $op->column, $collation ?? 'its collation'),
        );
    }

    public static function nulls(Operation $op, StrictMode $mode): Finding
    {
        $why = $op instanceof UniqueIndex ? 'is becoming a primary key' : 'becomes NOT NULL (no ->nullable() in the change() chain)';

        return self::make(
            Rule::NotNullViolation, Severity::Conflict, $op,
            sprintf('%s.%s %s and has NULL rows', $op->table, $op->column, $why)
                .self::coercionNote($mode),
        );
    }

    /** @param  'orphans'|'incompatible_types'|'parent_not_unique'  $reason */
    public static function foreignKey(Operation $op, string $parent, string $reason): Finding
    {
        $message = match ($reason) {
            'orphans' => sprintf('%s.%s has values with no matching row in %s', $op->table, $op->column, $parent),
            'incompatible_types' => sprintf('%s.%s and the referenced column in %s have incompatible types', $op->table, $op->column, $parent),
            'parent_not_unique' => sprintf('the referenced columns in %s are not a primary or unique key, which this server requires', $parent),
        };

        return self::make(Rule::ForeignKeyOrphans, Severity::Conflict, $op, $message, reason: $reason);
    }

    public static function outOfRange(ColumnChange $op, string $type, StrictMode $mode): Finding
    {
        return self::make(
            Rule::IntegerOutOfRange, Severity::Conflict, $op,
            sprintf('%s.%s has values outside the range of %s', $op->table, $op->column, $type).self::coercionNote($mode),
        );
    }

    public static function decimalOutOfRange(ColumnChange $op, StrictMode $mode): Finding
    {
        return self::make(
            Rule::DecimalOutOfRange, Severity::Conflict, $op,
            sprintf('%s.%s has values that do not fit in decimal(%d, %d) after rounding to %d decimal places', $op->table, $op->column, $op->precision, $op->scale, $op->scale)
                .self::coercionNote($mode),
        );
    }

    public static function decimalRounded(ColumnChange $op): Finding
    {
        return self::make(
            Rule::DecimalOutOfRange, Severity::Review, $op,
            sprintf('%s.%s has values with more than %d decimal places; the server rounds them silently', $op->table, $op->column, $op->scale),
            reason: 'rounded',
        );
    }

    public static function enumNotAllowed(ColumnChange $op, StrictMode $mode): Finding
    {
        return self::make(
            Rule::EnumValueNotAllowed, Severity::Conflict, $op,
            sprintf('%s.%s has values that are not in the new enum list', $op->table, $op->column).self::coercionNote($mode),
        );
    }

    public static function enumNormalized(ColumnChange $op): Finding
    {
        return self::make(
            Rule::EnumValueNotAllowed, Severity::Review, $op,
            sprintf('%s.%s has values that match the enum list only by case, accents or trailing spaces; MySQL will silently rewrite them to the listed spelling', $op->table, $op->column),
            reason: 'value_normalized',
        );
    }

    /** @param  'invalid_implicit_value'|'null_rows'|'duplicate_fill'|'missing_parent_key'|'zero_timestamp'|'implicit_default'  $reason */
    public static function newColumn(AddColumn $op, string $reason, ?string $type = null): Finding
    {
        [$severity, $message] = match ($reason) {
            'invalid_implicit_value' => [Severity::Conflict, sprintf('%s.%s is NOT NULL without a default, and this server has no valid implicit value for its type to give the existing rows', $op->table, $op->column)],
            'null_rows' => [Severity::Conflict, sprintf('%s.%s is NOT NULL without a default: existing rows would get NULL, which the server refuses', $op->table, $op->column)],
            'duplicate_fill' => [Severity::Conflict, sprintf('%s.%s is unique and NOT NULL: every existing row would get the same value', $op->table, $op->column)],
            'missing_parent_key' => [Severity::Conflict, sprintf('%s.%s is NOT NULL: existing rows would get a value with no matching row in %s', $op->table, $op->column, $op->references[0] ?? 'the parent table')],
            'zero_timestamp' => [Severity::Review, sprintf('%s.%s is a NOT NULL timestamp without a default: existing rows would get 0000-00-00 00:00:00', $op->table, $op->column)],
            'implicit_default' => [Severity::Review, sprintf('%s.%s is NOT NULL without a default: existing rows would get the implicit %s value', $op->table, $op->column, $type ?? 'zero')],
        };

        return self::make(Rule::NewColumnOnExistingRows, $severity, $op, $message, reason: $reason);
    }

    public static function truncation(Operation $op, int $length, StrictMode $mode): Finding
    {
        return self::make(
            Rule::VarcharTruncation, Severity::Conflict, $op,
            sprintf('%s.%s has values longer than the new limit of %d characters', $op->table, $op->column, $length)
                .self::coercionNote($mode),
        );
    }

    public static function trailingSpaces(Operation $op, int $length, string $server = 'MySQL'): Finding
    {
        $how = $server === 'MySQL' ? 'MySQL trims them with a warning, even in strict mode' : $server.' trims them silently';

        return self::make(
            Rule::VarcharTruncation, Severity::Review, $op,
            sprintf('%s.%s has values that exceed %d characters only through trailing spaces; %s', $op->table, $op->column, $length, $how),
            reason: 'trailing_spaces',
        );
    }

    /** @param list<string> $attributes */
    public static function dropsAttributes(Operation $op, array $attributes): Finding
    {
        return self::make(
            Rule::ChangeDropsAttributes, Severity::Review, $op,
            sprintf('change() will drop the existing %s on %s.%s', implode(', ', $attributes), $op->table, $op->column),
            attributes: $attributes,
        );
    }

    public static function unsupportedSyntax(string $reason, ?int $line, ?string $table = null, ?string $column = null): Finding
    {
        return new Finding(
            Rule::UnsupportedSyntax->value, Severity::Review,
            'Not analyzed: '.self::REASONS[$reason], Rule::UnsupportedSyntax->remediation(),
            $table, $column, $line, reason: $reason,
        );
    }

    public static function unsupportedSchema(string $reason, Operation $op): Finding
    {
        return self::make(
            Rule::UnsupportedSchema, Severity::Review, $op,
            sprintf('%s.%s: %s', $op->table, $op->column, self::REASONS[$reason]),
            reason: $reason,
        );
    }

    public static function fileUnsupportedSchema(string $reason): Finding
    {
        return new Finding(
            Rule::UnsupportedSchema->value, Severity::Review,
            'Not analyzed: '.self::REASONS[$reason], Rule::UnsupportedSchema->remediation(), reason: $reason,
        );
    }

    public static function connectionOverride(string $reason, ?int $line): Finding
    {
        return new Finding(
            Rule::ConnectionOverride->value, Severity::Review,
            'The whole file was not analyzed: '.self::REASONS[$reason], Rule::ConnectionOverride->remediation(),
            line: $line, reason: $reason,
        );
    }

    public static function nonStrict(StrictMode $mode): Finding
    {
        $state = $mode === StrictMode::Disabled ? 'without strict mode' : 'with an unknown SQL mode';

        return new Finding(
            Rule::NonStrictSqlMode->value, Severity::Review,
            "The migration connection would run {$state}: ALTER may fail or silently coerce values, depending on the operation and the effective session settings",
            Rule::NonStrictSqlMode->remediation(), reason: $mode->value,
        );
    }

    public static function alreadyApplied(): Finding
    {
        return new Finding(
            Rule::AlreadyApplied->value, Severity::Review,
            'The migration is already recorded in the migrations table; the schema has already changed, so no data was checked',
            Rule::AlreadyApplied->remediation(),
        );
    }

    private static function coercionNote(StrictMode $mode): string
    {
        return $mode === StrictMode::Enabled
            ? ''
            : ' (the migration connection is not known to use strict mode: ALTER may fail or coerce these values)';
    }

    /** @param list<string> $attributes */
    private static function make(
        Rule $rule, Severity $severity, Operation $op, string $message,
        array $attributes = [], ?string $reason = null,
    ): Finding {
        return new Finding(
            $rule->value, $severity, $message, $rule->remediation(),
            $op->table, $op->column, $op->line, $attributes, $reason,
        );
    }
}
