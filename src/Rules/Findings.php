<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use IsmailElbery\MigrationDataCheck\Data\Finding;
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
        'unique_with_options' => 'composite, named or algorithm-specific unique indexes are not analyzed',
        'index' => 'this index is not analyzed',
        'foreign_key' => 'foreign keys are not analyzed in this version',
        'convention_foreign_key' => 'foreignId()->constrained() infers the parent table from naming conventions',
        'new_column' => 'adding a column is not analyzed',
        'drop_or_rename' => 'drops and renames are not analyzed',
        'same_column_modified_twice' => 'several statements change this column; checks are deferred',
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
        'unsupported_type' => 'the existing column type is not VARCHAR',
        'charset_conversion' => 'the change converts the character set or collation, which is not analyzed',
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
            sprintf('%s.%s has duplicate values under %s', $op->table, $op->column, $collation ?? 'its collation'),
        );
    }

    public static function nulls(Operation $op, StrictMode $mode): Finding
    {
        return self::make(
            Rule::NotNullViolation, Severity::Conflict, $op,
            sprintf('%s.%s becomes NOT NULL (no ->nullable() in the change() chain) and has NULL rows', $op->table, $op->column)
                .self::coercionNote($mode),
        );
    }

    public static function truncation(Operation $op, int $length, StrictMode $mode): Finding
    {
        return self::make(
            Rule::VarcharTruncation, Severity::Conflict, $op,
            sprintf('%s.%s has values longer than the new limit of %d characters', $op->table, $op->column, $length)
                .self::coercionNote($mode),
        );
    }

    public static function trailingSpaces(Operation $op, int $length): Finding
    {
        return self::make(
            Rule::VarcharTruncation, Severity::Review, $op,
            sprintf('%s.%s has values that exceed %d characters only through trailing spaces; MySQL trims them with a warning, even in strict mode', $op->table, $op->column, $length),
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
