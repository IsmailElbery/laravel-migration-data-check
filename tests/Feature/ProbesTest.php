<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Support\Facades\DB;
use IsmailElbery\MigrationDataCheck\Rules\Probes;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;

/**
 * Checkpoint 1: the probes find the guide's conflicts on real MySQL, through
 * the SELECT-only inspector account.
 */
final class ProbesTest extends TestCase
{
    private Probes $probes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->probes = new Probes;
    }

    private function inspector()
    {
        return DB::connection('preflight');
    }

    public function test_fixture_conflicts_are_found(): void
    {
        $this->createUsersFixture();

        self::assertTrue($this->probes->hasDuplicates($this->inspector(), 'users', 'email'), 'dev@ and DEV@ collide under utf8mb4_0900_ai_ci');
        self::assertTrue($this->probes->hasNulls($this->inspector(), 'users', 'phone'));
        self::assertTrue($this->probes->exceedsLength($this->inspector(), 'users', 'nickname', 20));
    }

    public function test_corrected_fixture_has_no_conflicts(): void
    {
        $this->createUsersFixture();
        $this->fixture()->update("UPDATE users SET email = 'other@example.test', phone = '222', nickname = 'short-two' WHERE id = 2");

        self::assertFalse($this->probes->hasDuplicates($this->inspector(), 'users', 'email'), 'two NULL emails are allowed by a unique index');
        self::assertFalse($this->probes->hasNulls($this->inspector(), 'users', 'phone'));
        self::assertFalse($this->probes->exceedsLength($this->inspector(), 'users', 'nickname', 20));
    }

    public function test_case_variants_are_not_duplicates_under_a_case_sensitive_collation(): void
    {
        $this->fixture()->unprepared("CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(191) COLLATE utf8mb4_0900_as_cs) ENGINE=InnoDB");
        $this->fixture()->unprepared("INSERT INTO users VALUES (1, 'dev@example.test'), (2, 'DEV@example.test')");

        self::assertFalse($this->probes->hasDuplicates($this->inspector(), 'users', 'email'));
    }

    public function test_accent_variants_are_duplicates_under_an_accent_insensitive_collation(): void
    {
        $this->fixture()->unprepared("CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(191)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci");
        $this->fixture()->unprepared("INSERT INTO users VALUES (1, 'josé@example.test'), (2, 'jose@example.test')");

        self::assertTrue($this->probes->hasDuplicates($this->inspector(), 'users', 'email'));
    }

    public function test_multibyte_value_of_exactly_the_limit_is_not_too_long(): void
    {
        $this->fixture()->unprepared("CREATE TABLE users (id INT PRIMARY KEY, nickname VARCHAR(100)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // 20 Arabic letters: 40 bytes, 20 characters.
        $this->fixture()->insert('INSERT INTO users VALUES (1, ?)', [str_repeat('م', 20)]);

        self::assertFalse($this->probes->exceedsLength($this->inspector(), 'users', 'nickname', 20));
        self::assertTrue($this->probes->exceedsLength($this->inspector(), 'users', 'nickname', 19));
    }

    public function test_trailing_spaces_are_told_apart_from_real_overflow(): void
    {
        $this->fixture()->unprepared("CREATE TABLE users (id INT PRIMARY KEY, nickname VARCHAR(100)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->fixture()->insert('INSERT INTO users VALUES (1, ?)', [str_repeat('a', 20).'   ']);

        self::assertFalse($this->probes->exceedsLength($this->inspector(), 'users', 'nickname', 20), 'only spaces exceed the limit');
        self::assertTrue($this->probes->exceedsLengthWithSpaces($this->inspector(), 'users', 'nickname', 20));
    }

    public function test_empty_table_has_no_conflicts(): void
    {
        $this->fixture()->unprepared(str_replace(strstr(file_get_contents(__DIR__.'/../Fixtures/users.sql'), 'INSERT'), '', file_get_contents(__DIR__.'/../Fixtures/users.sql')));

        self::assertFalse($this->probes->hasDuplicates($this->inspector(), 'users', 'email'));
        self::assertFalse($this->probes->hasNulls($this->inspector(), 'users', 'phone'));
        self::assertFalse($this->probes->exceedsLengthWithSpaces($this->inspector(), 'users', 'nickname', 20));
    }

    public function test_inspector_account_cannot_write(): void
    {
        $this->createUsersFixture();

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->inspector()->update('UPDATE users SET nickname = NULL');
    }
}
