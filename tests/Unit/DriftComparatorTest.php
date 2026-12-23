<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Unit;

use IsmailElbery\MigrationDataCheck\Drift\ColumnSchema;
use IsmailElbery\MigrationDataCheck\Drift\Comparator;
use IsmailElbery\MigrationDataCheck\Drift\Difference;
use IsmailElbery\MigrationDataCheck\Drift\ForeignKeySchema;
use IsmailElbery\MigrationDataCheck\Drift\IndexSchema;
use IsmailElbery\MigrationDataCheck\Drift\Schema;
use IsmailElbery\MigrationDataCheck\Drift\TableSchema;
use PHPUnit\Framework\TestCase;

final class DriftComparatorTest extends TestCase
{
    private static function users(array $columns = [], ?array $indexes = null, array $fks = [], array $attributes = ['engine' => 'InnoDB']): TableSchema
    {
        return new TableSchema(
            'users',
            $columns ?: [
                new ColumnSchema('id', 'bigint unsigned', false, autoIncrement: true),
                new ColumnSchema('email', 'varchar(191)', false, collation: 'utf8mb4_unicode_ci'),
                new ColumnSchema('phone', 'varchar(20)', true),
            ],
            $indexes ?? [new IndexSchema('PRIMARY', ['id'], true, true), new IndexSchema('users_email_unique', ['email'], true)],
            $fks,
            $attributes,
        );
    }

    /** @return list<string> "kind object table.name [attributes]" */
    private static function summary(array $differences): array
    {
        return array_map(fn (Difference $d) => trim(sprintf('%s %s %s%s %s',
            $d->kind, $d->object, $d->table, $d->name === null ? '' : '.'.$d->name, implode(',', $d->attributes))), $differences);
    }

    public function test_identical_schemas_have_no_differences(): void
    {
        self::assertSame([], (new Comparator)->compare(Schema::of([self::users()]), Schema::of([self::users()])));
    }

    public function test_extra_and_missing_tables_with_ignore_patterns(): void
    {
        $actual = Schema::of([self::users(), new TableSchema('audit_logs', []), new TableSchema('telescope_entries', [])]);
        $expected = Schema::of([self::users(), new TableSchema('Sessions', [])]);

        $differences = (new Comparator)->compare($actual, $expected, ['telescope_*']);

        self::assertSame(['extra table audit_logs', 'missing table Sessions'], self::summary($differences));
        self::assertSame('not created by any migration', $differences[0]->description);
    }

    public function test_columns_extra_missing_and_different(): void
    {
        $actual = self::users([
            new ColumnSchema('id', 'bigint unsigned', false, autoIncrement: true),
            new ColumnSchema('EMAIL', 'varchar(191)', true, hasDefault: true, collation: 'utf8mb4_bin'),
            new ColumnSchema('phone', 'varchar(30)', true),
            new ColumnSchema('legacy_code', 'varchar(40)', true),
        ]);

        $differences = (new Comparator)->compare(Schema::of([$actual]), Schema::of([self::users()]));

        self::assertSame([
            'different column users.EMAIL nullable,default,collation',
            'extra column users.legacy_code',
            'different column users.phone type',
        ], self::summary($differences), 'names match case-insensitively; sorted by name');

        self::assertSame(['actual' => 'NULL', 'expected' => 'NOT NULL'], $differences[0]->details['nullable']);
        self::assertArrayNotHasKey('default', $differences[0]->details, 'a default is reported as differing, never shown');
        self::assertSame(['actual' => 'varchar(30)', 'expected' => 'varchar(20)'], $differences[2]->details['type']);
        self::assertSame(['actual' => 'varchar(40)', 'expected' => null], $differences[1]->details['type']);
    }

    public function test_missing_column(): void
    {
        $actual = self::users([
            new ColumnSchema('id', 'bigint unsigned', false, autoIncrement: true),
            new ColumnSchema('email', 'varchar(191)', false, collation: 'utf8mb4_unicode_ci'),
        ]);

        self::assertSame(['missing column users.phone'], self::summary((new Comparator)->compare(Schema::of([$actual]), Schema::of([self::users()]))));
    }

    public function test_indexes_match_by_structure_not_by_name(): void
    {
        $actual = self::users(indexes: [
            new IndexSchema('PRIMARY', ['id'], true, true),
            new IndexSchema('my_own_name', ['EMAIL'], true),
            new IndexSchema('users_phone_index', ['phone'], false),
            new IndexSchema('users_phone_index2', ['phone'], false),
        ]);
        $expected = self::users(indexes: [
            new IndexSchema('PRIMARY', ['id'], true, true),
            new IndexSchema('users_email_unique', ['email'], true),
            new IndexSchema('users_phone_index', ['phone'], false),
            new IndexSchema('users_email_phone_index', ['email', 'phone'], false),
        ]);

        $differences = (new Comparator)->compare(Schema::of([$actual]), Schema::of([$expected]));

        self::assertSame(['missing index users.users_email_phone_index', 'extra index users.users_phone_index2'], self::summary($differences), 'my_own_name matches users_email_unique');
        self::assertSame('index', $differences[0]->description);
        self::assertSame(['actual' => null, 'expected' => 'email, phone'], $differences[0]->details['columns']);
    }

    public function test_a_unique_index_is_not_a_plain_index(): void
    {
        $actual = self::users(indexes: [new IndexSchema('PRIMARY', ['id'], true, true), new IndexSchema('users_email_unique', ['email'], false)]);

        self::assertSame(
            ['extra index users.users_email_unique', 'missing index users.users_email_unique'],
            self::summary((new Comparator)->compare(Schema::of([$actual]), Schema::of([self::users()]))),
        );
    }

    public function test_foreign_keys(): void
    {
        $team = new ForeignKeySchema('users_team_id_foreign', ['team_id'], 'teams', ['id'], 'cascade');
        $actual = self::users(fks: [
            new ForeignKeySchema('fk_whatever', ['team_id'], 'teams', ['id'], 'restrict'),
            new ForeignKeySchema('users_owner_id_foreign', ['owner_id'], 'users', ['id']),
        ]);
        $expected = self::users(fks: [$team, new ForeignKeySchema('users_country_id_foreign', ['country_id'], 'countries', ['id'])]);

        $differences = (new Comparator)->compare(Schema::of([$actual]), Schema::of([$expected]));

        self::assertSame([
            'different foreign_key users.fk_whatever on_delete',
            'missing foreign_key users.users_country_id_foreign',
            'extra foreign_key users.users_owner_id_foreign',
        ], self::summary($differences));
        self::assertSame(['actual' => 'restrict', 'expected' => 'cascade'], $differences[0]->details['on_delete']);
        self::assertSame('(owner_id) references users (id)', $differences[2]->description);
    }

    public function test_table_attributes(): void
    {
        $actual = self::users(attributes: ['engine' => 'MyISAM', 'collation' => 'utf8mb4_unicode_ci']);
        $expected = self::users(attributes: ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci']);

        $differences = (new Comparator)->compare(Schema::of([$actual]), Schema::of([$expected]));

        self::assertSame(['different table users engine'], self::summary($differences));
        self::assertSame(['actual' => 'MyISAM', 'expected' => 'InnoDB'], $differences[0]->details['engine']);
    }
}
