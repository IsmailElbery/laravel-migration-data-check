<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Unit;

use IsmailElbery\MigrationDataCheck\Drift\ColumnSchema;
use IsmailElbery\MigrationDataCheck\Drift\Comparator;
use IsmailElbery\MigrationDataCheck\Drift\DriftResult;
use IsmailElbery\MigrationDataCheck\Drift\MigrationWriter;
use IsmailElbery\MigrationDataCheck\Drift\Schema;
use IsmailElbery\MigrationDataCheck\Drift\TableSchema;
use PHPUnit\Framework\TestCase;

final class MigrationWriterTest extends TestCase
{
    /** @param  list<ColumnSchema>  $extra */
    private function source(string $driver, array $extra, string $connection = 'preflight'): ?array
    {
        $base = [new ColumnSchema('id', $driver === 'mysql' ? 'bigint unsigned' : 'bigint', false, autoIncrement: true)];
        $actual = Schema::of([new TableSchema('users', [...$base, ...$extra])]);
        $expected = Schema::of([new TableSchema('users', $base)]);
        $differences = (new Comparator)->compare($actual, $expected);
        $result = new DriftResult(DriftResult::DRIFT, false, $connection, 'reference', 1, $differences, [], [], [], [], 0.0);

        return (new MigrationWriter($driver))->write($result, $actual, '2026-12-23 00:00:00');
    }

    public static function mysqlTypes(): iterable
    {
        yield ['int', "\$table->integer('c');"];
        yield ['int unsigned', "\$table->unsignedInteger('c');"];
        yield ['tinyint(1)', "\$table->boolean('c');"];
        yield ['tinyint unsigned', "\$table->unsignedTinyInteger('c');"];
        yield ['smallint', "\$table->smallInteger('c');"];
        yield ['mediumint unsigned', "\$table->unsignedMediumInteger('c');"];
        yield ['bigint', "\$table->bigInteger('c');"];
        yield ['varchar(191)', "\$table->string('c', 191);"];
        yield ['char(36)', "\$table->char('c', 36);"];
        yield ['decimal(8,2)', "\$table->decimal('c', 8, 2);"];
        yield ['datetime', "\$table->dateTime('c', 0);"];
        yield ['timestamp(6)', "\$table->timestamp('c', 6);"];
        yield ['time', "\$table->time('c', 0);"];
        yield ['longtext', "\$table->longText('c');"];
        yield ['float', "\$table->float('c', 24);"];
        yield ['binary(16)', "\$table->binary('c', 16, true);"];
        yield ['varbinary(20)', "\$table->binary('c', 20);"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mysqlTypes')]
    public function test_mysql_types(string $type, string $call): void
    {
        self::assertStringContainsString($call, $this->source('mysql', [new ColumnSchema('c', $type, false)])['source']);
    }

    public static function postgresTypes(): iterable
    {
        yield ['integer', "\$table->integer('c');"];
        yield ['character varying(20)', "\$table->string('c', 20);"];
        yield ['character(2)', "\$table->char('c', 2);"];
        yield ['numeric(10,3)', "\$table->decimal('c', 10, 3);"];
        yield ['timestamp(0) without time zone', "\$table->timestamp('c', 0);"];
        yield ['timestamp(3) with time zone', "\$table->timestampTz('c', 3);"];
        yield ['time(0) without time zone', "\$table->time('c', 0);"];
        yield ['jsonb', "\$table->jsonb('c');"];
        yield ['bytea', "\$table->binary('c');"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('postgresTypes')]
    public function test_postgres_types(string $type, string $call): void
    {
        self::assertStringContainsString($call, $this->source('pgsql', [new ColumnSchema('c', $type, false)])['source']);
    }

    public function test_types_without_a_mapping_become_todos(): void
    {
        foreach ([['mysql', "set('a','b')"], ['mysql', 'decimal(8,2) unsigned'], ['pgsql', 'timestamp with time zone'], ['pgsql', 'character varying'], ['pgsql', 'real']] as [$driver, $type]) {
            $written = $this->source($driver, [new ColumnSchema('c', $type, true)]);
            self::assertSame(['adopted' => 0, 'todos' => 1], array_slice($written, 1), $type);
            self::assertStringNotContainsString("Schema::hasColumn('users', 'c')", $written['source'], $type);
        }
    }

    public function test_names_cannot_escape_strings_comments_or_php_mode(): void
    {
        $evil = "x');\n?><?php system('id'); /*";
        $written = $this->source('mysql', [
            new ColumnSchema($evil, 'int', true),
            new ColumnSchema($evil.'2', "enum('*/ ?>')", true),
        ], "conn */ ?>\nphpinfo();");

        $file = tempnam(sys_get_temp_dir(), 'mdc').'.php';
        file_put_contents($file, $written['source']);
        try {
            exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1', $lint, $code);
            self::assertSame(0, $code, implode("\n", $lint));

            // Only the expected tokens: one open tag, no inline HTML, no close tag.
            $tokens = array_filter(token_get_all($written['source']), 'is_array');
            $names = array_count_values(array_map(fn (array $t) => token_name($t[0]), $tokens));
            self::assertSame(1, $names['T_OPEN_TAG']);
            self::assertArrayNotHasKey('T_CLOSE_TAG', $names);
            self::assertArrayNotHasKey('T_INLINE_HTML', $names);
            self::assertStringNotContainsString('system(', implode('', array_map(
                fn (array $t) => $t[1], array_filter($tokens, fn (array $t) => $t[0] === T_STRING),
            )));
        } finally {
            unlink($file);
        }
    }

    public function test_nothing_to_adopt_returns_null(): void
    {
        $actual = Schema::of([new TableSchema('users', [new ColumnSchema('phone', 'varchar(30)', true)])]);
        $expected = Schema::of([new TableSchema('users', [new ColumnSchema('phone', 'varchar(20)', true)])]);
        $result = new DriftResult(DriftResult::DRIFT, false, 'a', 'b', 1, (new Comparator)->compare($actual, $expected), [], [], [], [], 0.0);

        self::assertNull((new MigrationWriter('mysql'))->write($result, $actual, 'now'));
    }
}
