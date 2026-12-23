<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

/**
 * Fixed, human-readable text for each error code. Nothing here comes from an
 * exception message.
 */
final class ErrorMessages
{
    private const MESSAGES = [
        'INVALID_ARGUMENTS' => 'Invalid options. migration:data-check needs --connection and either --file (a migration basename) or --pending; migration:drift needs --connection and --against, and --ignore-table takes table names with * or ? wildcards. --format is text, json or github.',
        'SCHEMA_DUMP_NOT_SUPPORTED' => 'No migration has run on the inspected database and a schema dump exists: migrate would load the dump first, which is not analyzed.',
        'FILE_NOT_FOUND' => 'The migration file was not found in database/migrations.',
        'FILE_OUTSIDE_MIGRATIONS' => 'The migration file resolves outside database/migrations.',
        'PARSE_FAILED' => 'The migration is not valid PHP.',
        'TARGET_NOT_CONFIGURED' => 'The migration connection is not defined in config/database.php.',
        'TARGET_UNSUPPORTED_DRIVER' => 'The migration connection must use the mysql or pgsql driver.',
        'DRIVER_MISMATCH' => 'The inspection connection and the migration connection use different drivers; --connection must point at a copy of the database the migration will run on.',
        'SAME_CONNECTION' => 'migration:drift needs two different connections: --connection (the inspected database) and --against (a database built by migrate from the files).',
        'GENERATE_FAILED' => 'The migration file could not be created in database/migrations: a file with that name already exists, or the directory is not writable. Nothing was overwritten.',
        'MIGRATIONS_TABLE_UNKNOWN' => 'config("database.migrations") does not name a valid migrations table.',
        'CONNECTION_NOT_CONFIGURED' => 'The inspection connection is not defined in config/database.php.',
        'UNSUPPORTED_DRIVER' => 'The inspection connection must use the mysql or pgsql driver (MariaDB is not supported).',
        'UNSUPPORTED_CONNECTION_CONFIG' => 'The inspection connection must be dedicated: no read/write split, table prefix or persistent connection.',
        'UNSUPPORTED_SERVER' => 'The inspected server must be MySQL 8.0 or later, or PostgreSQL 14 or later.',
        'CONNECTION_FAILED' => 'Could not connect to the inspected database.',
        'CONNECTION_LOST' => 'The inspection connection was lost; it is never retried. Rerun the check.',
        'ACCESS_DENIED' => 'The inspection account lacks a privilege it needs (SELECT on the data, the migrations table and the catalog: information_schema on MySQL, pg_catalog on PostgreSQL).',
        'SETUP_FAILED' => 'The inspection session could not be set up.',
        'METADATA_FAILED' => 'Reading the table metadata failed.',
        'SNAPSHOT_FAILED' => 'The read-only snapshot could not be started.',
        'PROBE_FAILED' => 'A check query failed.',
        'PROBE_TIMEOUT' => 'A check query exceeded its time limit (max_execution_time on MySQL, statement_timeout on PostgreSQL). Run against a replica or copy with more headroom, or check the indexes.',
        'LOCK_WAIT_TIMEOUT' => 'The inspector waited too long for a lock: DDL is running on the table. Rerun when it finishes, preferably on a replica.',
        'SNAPSHOT_INVALIDATED' => 'The table definition changed during the check. Rerun: no data change is needed.',
        'METADATA_CHANGED' => 'The table metadata changed while the check ran, so the results may be unreliable. Rerun: no data change is needed.',
        'METADATA_RECHECK_FAILED' => 'The metadata could not be re-read after the check.',
        'ROLLBACK_FAILED' => 'The read-only snapshot could not be rolled back cleanly. Results read inside it remain valid.',
        'PURGE_FAILED' => 'The inspection connection could not be closed cleanly.',
        'INTERNAL_ERROR' => 'Unexpected internal error.',
    ];

    public static function for(string $code): string
    {
        return self::MESSAGES[$code] ?? self::MESSAGES['INTERNAL_ERROR'];
    }
}
