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
