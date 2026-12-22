<?php

namespace IsmailElbery\MigrationDataCheck\Inspection;

/**
 * Table and column names the checks accept. Names are still bound or
 * wrapped by Laravel; this keeps unusual names out of the supported path.
 */
final class Identifier
{
    public const PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    public static function valid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1 && strlen($name) <= 64;
    }
}
