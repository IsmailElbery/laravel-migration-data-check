<?php

namespace IsmailElbery\MigrationDataCheck\Dialect;

use IsmailElbery\MigrationDataCheck\Dialect\MySql\MySqlDialect;
use IsmailElbery\MigrationDataCheck\Dialect\Postgres\PostgresDialect;

final class Dialects
{
    /** The dialect for a connection driver, or null when it is not supported. */
    public static function for(mixed $driver): ?Dialect
    {
        return match ($driver) {
            'mysql' => new MySqlDialect,
            'pgsql' => new PostgresDialect,
            default => null,
        };
    }
}
