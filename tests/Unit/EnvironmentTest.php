<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Unit;

use IsmailElbery\MigrationDataCheck\Data\StrictMode;
use IsmailElbery\MigrationDataCheck\Environment\ConnectionPolicy;
use IsmailElbery\MigrationDataCheck\Environment\StrictModeEstimator;
use IsmailElbery\MigrationDataCheck\Parsing\ConnectionDeclaration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    public static function modes(): array
    {
        return [
            'strict true' => [['strict' => true], StrictMode::Enabled],
            'strict false' => [['strict' => false], StrictMode::Disabled],
            'strict missing: server default' => [[], StrictMode::Unknown],
            'strict null' => [['strict' => null], StrictMode::Unknown],
            'modes null with strict true (isset, like Laravel)' => [['modes' => null, 'strict' => true], StrictMode::Enabled],
            'explicit modes win over strict' => [['modes' => ['NO_ENGINE_SUBSTITUTION'], 'strict' => true], StrictMode::Disabled],
            'explicit strict mode' => [['modes' => ['strict_trans_tables'], 'strict' => false], StrictMode::Enabled],
            'empty modes list' => [['modes' => [], 'strict' => true], StrictMode::Disabled],
            'modes not an array' => [['modes' => 'STRICT_ALL_TABLES'], StrictMode::Unknown],
            'suspicious mode string' => [['modes' => ["STRICT_ALL_TABLES' --"]], StrictMode::Unknown],
            'URL override' => [['url' => 'mysql://x', 'strict' => true], StrictMode::Unknown],
            'read/write split' => [['read' => [], 'strict' => true], StrictMode::Unknown],
            'custom session init' => [['strict' => true, 'options' => [1002 => 'SET sql_mode=""']], StrictMode::Unknown],
            'missing definition' => [null, StrictMode::Unknown],
        ];
    }

    #[DataProvider('modes')]
    public function test_strict_mode_estimate(?array $config, StrictMode $expected): void
    {
        self::assertSame($expected, (new StrictModeEstimator)->estimate($config));
    }

    public function test_connection_policy(): void
    {
        $policy = new ConnectionPolicy;
        $d = fn (?string $name, int $line = 5) => new ConnectionDeclaration($name, $line);

        self::assertNull($policy->decide([], 'mysql'), 'no override: use the target');
        self::assertNull($policy->decide([$d('mysql'), $d('mysql', 9)], 'mysql'), 'repeated matching name');
        self::assertSame('connection_mismatch', $policy->decide([$d('reporting')], 'mysql')?->reason);
        self::assertSame('computed_connection', $policy->decide([$d('mysql'), $d(null, 9)], 'mysql')?->reason);
        self::assertSame('multiple_connections', $policy->decide([$d('mysql'), $d('other', 9)], 'mysql')?->reason);
        self::assertSame(5, $policy->decide([$d('reporting')], 'mysql')?->line);
    }
}
