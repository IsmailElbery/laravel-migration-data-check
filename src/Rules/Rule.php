<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

/**
 * Stable rule codes. Each one has a documentation page under docs/rules.
 */
enum Rule: string
{
    case UniqueDuplicate = 'DC001';
    case NotNullViolation = 'DC002';
    case VarcharTruncation = 'DC003';
    case ChangeDropsAttributes = 'DC004';
    case ForeignKeyOrphans = 'DC005';
    case IntegerOutOfRange = 'DC006';
    case EnumValueNotAllowed = 'DC007';
    case NewColumnOnExistingRows = 'DC008';
    case DecimalOutOfRange = 'DC009';
    case UnsupportedSyntax = 'DC010';
    case UnsupportedSchema = 'DC011';
    case ConnectionOverride = 'DC012';
    case NonStrictSqlMode = 'DC100';
    case AlreadyApplied = 'DC101';

    public function title(): string
    {
        return match ($this) {
            self::UniqueDuplicate => 'UNIQUE_DUPLICATE',
            self::NotNullViolation => 'NOT_NULL_VIOLATION',
            self::VarcharTruncation => 'VARCHAR_TRUNCATION',
            self::ChangeDropsAttributes => 'CHANGE_DROPS_ATTRIBUTES',
            self::ForeignKeyOrphans => 'FOREIGN_KEY_ORPHANS',
            self::IntegerOutOfRange => 'INTEGER_OUT_OF_RANGE',
            self::EnumValueNotAllowed => 'ENUM_VALUE_NOT_ALLOWED',
            self::NewColumnOnExistingRows => 'NEW_COLUMN_ON_EXISTING_ROWS',
            self::DecimalOutOfRange => 'DECIMAL_OUT_OF_RANGE',
            self::UnsupportedSyntax => 'UNSUPPORTED_SYNTAX',
            self::UnsupportedSchema => 'UNSUPPORTED_SCHEMA',
            self::ConnectionOverride => 'CONNECTION_OVERRIDE',
            self::NonStrictSqlMode => 'NON_STRICT_SQL_MODE',
            self::AlreadyApplied => 'ALREADY_APPLIED',
        };
    }

    public function remediation(): string
    {
        return match ($this) {
            self::UniqueDuplicate => 'Review record ownership before merging or changing the duplicate rows, then rerun.',
            self::NotNullViolation => 'Run an approved backfill in a separate deployment, or add ->nullable() if NULL is intended.',
            self::VarcharTruncation => 'Shorten or archive the long values first, or keep the current length.',
            self::ChangeDropsAttributes => 'Restate the listed modifiers in the change() chain.',
            self::ForeignKeyOrphans => 'Find out why rows point to missing parents before deleting or re-linking them, or fix the column definitions, then rerun.',
            self::IntegerOutOfRange => 'Keep a type wide enough for the existing values, or fix the out-of-range rows in a separate deployment first.',
            self::EnumValueNotAllowed => 'Add the missing values to the enum list, or migrate the rows to allowed values in a separate deployment first.',
            self::NewColumnOnExistingRows => 'Make the column nullable, give it a valid default, or add it nullable, backfill, then make it NOT NULL in a later migration.',
            self::DecimalOutOfRange => 'Keep enough digits for the existing values, or fix the rows in a separate deployment first; round explicitly if fewer decimal places are intended.',
            self::UnsupportedSyntax => 'Review this statement manually: it was not analyzed.',
            self::UnsupportedSchema => 'Review this operation manually: the existing schema is outside what the checks support.',
            self::ConnectionOverride => 'Make the migration run on the connection passed as --migration-connection, or review it manually.',
            self::NonStrictSqlMode => 'Enable "strict" on the migration connection, or verify the deployment session and review potential coercion.',
            self::AlreadyApplied => 'Nothing to check: the migration is already recorded as run. Check the --file and the inspected database.',
        };
    }

    public function docsUrl(): string
    {
        return 'https://github.com/IsmailElbery/laravel-migration-data-check/blob/main/docs/rules/'.$this->value.'.md';
    }
}
