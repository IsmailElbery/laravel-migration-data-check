<?php

namespace IsmailElbery\MigrationDataCheck\Environment;

use IsmailElbery\MigrationDataCheck\Data\StrictMode;

/**
 * Estimates the SQL mode the *migration* connection will run with, from its
 * configuration only. It mirrors Laravel's MySqlConnector::getSqlMode() and
 * never looks at the inspected server's own mode.
 */
final class StrictModeEstimator
{
    /** PDO::MYSQL_ATTR_INIT_COMMAND / Pdo\Mysql::ATTR_INIT_COMMAND. */
    private const MYSQL_ATTR_INIT_COMMAND = 1002;

    /** @param  array<string, mixed>|null  $config */
    public function estimate(?array $config): StrictMode
    {
        // Missing definitions, URL overrides, read/write splits and custom
        // session initialization can all change the mode: don't guess.
        if ($config === null
            || isset($config['url'])
            || isset($config['read'])
            || isset($config['write'])
            || isset($config['options'][self::MYSQL_ATTR_INIT_COMMAND])) {
            return StrictMode::Unknown;
        }

        // Laravel's connector uses isset(): 'modes' => null counts as absent.
        if (isset($config['modes'])) {
            $modes = $config['modes'];

            if (! is_array($modes)) {
                return StrictMode::Unknown;
            }

            foreach ($modes as $mode) {
                if (! is_string($mode) || ! preg_match('/^[A-Za-z0-9_]+$/', $mode)) {
                    return StrictMode::Unknown;
                }
            }

            $strict = ['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'];

            return array_intersect($strict, array_map('strtoupper', $modes)) !== []
                ? StrictMode::Enabled
                : StrictMode::Disabled;
        }

        return match ($config['strict'] ?? null) {
            true => StrictMode::Enabled,
            false => StrictMode::Disabled,
            default => StrictMode::Unknown,
        };
    }
}
