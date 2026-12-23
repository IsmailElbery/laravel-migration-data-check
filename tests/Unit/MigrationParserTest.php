<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Unit;

use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\CreateTable;
use IsmailElbery\MigrationDataCheck\Data\UniqueIndex;
use IsmailElbery\MigrationDataCheck\Parsing\MigrationParser;
use IsmailElbery\MigrationDataCheck\Parsing\ParsedMigration;
use IsmailElbery\MigrationDataCheck\Parsing\ParseFailure;
use PHPUnit\Framework\TestCase;

final class MigrationParserTest extends TestCase
{
    private function parse(string $source): ParsedMigration
    {
        return (new MigrationParser)->parse($source, 'database/migrations/x.php');
    }

    /** Wraps statements in an anonymous migration whose up() body starts on line 10. */
    private function migration(string $up, string $members = ''): string
    {
        return <<<PHP
<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void {
{$up}
    }
{$members}
};
PHP;
    }

    private function table(string $body, string $param = '$table'): string
    {
        return "        Schema::table('users', function (Blueprint {$param}) {\n{$body}\n        });";
    }

    /** @return list<string|null> */
    private function reasons(ParsedMigration $parsed): array
    {
        return array_map(fn ($f) => $f->reason, $parsed->findings);
    }

    public function test_the_guide_fixture_yields_three_operations_on_the_right_lines(): void
    {
        $parsed = $this->parse(file_get_contents(__DIR__.'/../Fixtures/migrations/2026_01_01_000001_constrain_users.php'));

        self::assertSame([], $parsed->findings);
        self::assertFalse($parsed->blocksProbes);
        self::assertSame([3, 3, 0], [$parsed->detected, $parsed->supported, $parsed->deferred]);

        [$email, $phone, $nickname] = $parsed->operations;

        self::assertInstanceOf(UniqueIndex::class, $email);
        self::assertSame(['users', ['email'], 'email', 11], [$email->table, $email->columns, $email->column, $email->line]);
        self::assertInstanceOf(ColumnChange::class, $phone);
        self::assertSame(['string', 'phone', 12, 30, false, []], [$phone->type, $phone->column, $phone->line, $phone->length, $phone->nullable, $phone->modifiers]);
        self::assertSame(['string', 'nickname', 13, 20, true], [$nickname->type, $nickname->column, $nickname->line, $nickname->length, $nickname->nullable]);
        self::assertTrue($nickname->restates('nullable'));
    }

    public function test_the_closure_parameter_name_does_not_matter(): void
    {
        $parsed = $this->parse($this->migration($this->table('            $blueprint->unique(\'email\');', '$blueprint')));

        self::assertCount(1, $parsed->operations);
        self::assertSame('email', $parsed->operations[0]->column);
    }

    public function test_arrow_functions_and_the_global_schema_alias_are_supported(): void
    {
        $parsed = $this->parse($this->migration("        \\Schema::table('users', fn (Blueprint \$t) => \$t->unique(['email']));"));

        self::assertCount(1, $parsed->operations);
        self::assertSame([], $parsed->findings);
    }

    public function test_modifiers_are_recorded_with_their_literal_values(): void
    {
        $parsed = $this->parse($this->migration($this->table(
            "            \$table->string('phone', 30)->nullable(false)->default('n/a')->comment('E.164')->charset('utf8mb4')->collation('utf8mb4_unicode_ci')->change();"
        )));

        $op = $parsed->operations[0];
        self::assertFalse($op->nullable, 'nullable(false) is an explicit NOT NULL');
        self::assertSame(
            ['nullable' => false, 'default' => 'n/a', 'comment' => 'E.164', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
            $op->modifiers,
        );
    }

    public function test_a_raw_update_is_reviewed_and_stops_all_probes_without_running(): void
    {
        $parsed = $this->parse($this->migration(
            "        DB::table('users')->update(['phone' => '000']);\n".$this->table('            $table->unique(\'email\');')
        ));

        self::assertTrue($parsed->blocksProbes);
        self::assertSame(['raw_statement'], $this->reasons($parsed));
        self::assertSame(10, $parsed->findings[0]->line);
        self::assertSame(2, $parsed->detected);
    }

    public function test_a_filesystem_side_effect_is_never_executed(): void
    {
        $marker = sys_get_temp_dir().'/mdc-parser-side-effect-'.getmypid();
        @unlink($marker);

        $parsed = $this->parse($this->migration("        file_put_contents('{$marker}', 'x');\n        exit(1);"));

        self::assertFileDoesNotExist($marker);
        self::assertTrue($parsed->blocksProbes);
        self::assertSame(['raw_statement', 'raw_statement'], $this->reasons($parsed));
    }

    public function test_control_flow_is_reviewed_and_blocks(): void
    {
        $parsed = $this->parse($this->migration("        if (true) {\n".$this->table('            $table->unique(\'email\');')."\n        }"));

        self::assertTrue($parsed->blocksProbes);
        self::assertSame(['control_flow'], $this->reasons($parsed));
        self::assertSame([], $parsed->operations, 'nothing inside a branch is analyzed');
    }

    public function test_a_literal_index_name_is_analyzed(): void
    {
        $parsed = $this->parse($this->migration($this->table(implode("\n", [
            "            \$table->unique('email', 'users_email_idx');",
            "            \$table->primary(['id', 'team_id'], 'users_pk');",
            "            \$table->unique('phone', \$name);",
        ]))));

        self::assertSame([['email'], ['id', 'team_id']], array_map(fn ($op) => $op->columns, $parsed->operations));
        self::assertSame(['dynamic_value'], $this->reasons($parsed), 'a computed name is not guessed');
    }

    public function test_column_local_reviews_do_not_block_other_checks(): void
    {
        $parsed = $this->parse($this->migration($this->table(implode("\n", [
            "            \$table->foreignIdFor(Team::class)->constrained();",
            "            \$table->unique(['email', 'team_id'], 'users_email_team', 'hash');",
            "            \$table->index('nickname');",
            "            \$table->foreign('owner_id')->references('id')->on('users')->deferrable();",
            "            \$table->string('phone')->change();",
            "            \$table->float('score')->change();",
            "            \$table->unique('username');",
        ]))));

        self::assertFalse($parsed->blocksProbes);
        self::assertSame(
            ['convention_foreign_key', 'unique_with_options', 'index', 'foreign_key', 'string_without_length', 'unsupported_change'],
            $this->reasons($parsed),
        );
        self::assertCount(1, $parsed->operations);
        self::assertSame([7, 1], [$parsed->detected, $parsed->supported]);
    }

    public function test_dynamic_values_and_unknown_methods_block(): void
    {
        foreach ([
            '            $table->unique($column);' => 'dynamic_value',
            '            $table->string($name, 20)->change();' => 'dynamic_value',
            "            \$table->{\$method}('email');" => 'dynamic_value',
            "            \$table->unique(column: 'email');" => 'dynamic_value',
            "            \$table->normalizeEmails('email');" => 'unknown_method',
            "            \$other->unique('email');" => 'unknown_receiver',
            "            \$table->string('phone', 30)->charset(\$charset)->change();" => 'computed_charset',
        ] as $statement => $reason) {
            $parsed = $this->parse($this->migration($this->table($statement)));

            self::assertTrue($parsed->blocksProbes, $statement);
            self::assertSame([$reason], $this->reasons($parsed), $statement);
        }
    }

    public function test_dynamic_table_name_blocks(): void
    {
        $parsed = $this->parse($this->migration("        Schema::table(\$name, function (Blueprint \$table) {\n            \$table->unique('email');\n        });"));

        self::assertTrue($parsed->blocksProbes);
        self::assertSame(['dynamic_value'], $this->reasons($parsed));
    }

    public function test_two_statements_on_the_same_column_are_deferred(): void
    {
        $parsed = $this->parse($this->migration($this->table(implode("\n", [
            "            \$table->unique('email');",
            "            \$table->string('EMAIL', 100)->change();",
            "            \$table->unique('phone');",
            "            \$table->dropColumn('nickname');",
            "            \$table->string('nickname', 20)->change();",
        ]))));

        self::assertSame(['phone'], array_map(fn ($op) => $op->column, $parsed->operations));
        self::assertSame(3, $parsed->deferred);
        self::assertSame(
            ['same_column_modified_twice', 'same_column_modified_twice', 'drop_or_rename', 'same_column_modified_twice'],
            $this->reasons($parsed),
        );
    }

    public function test_rules_only_in_down_are_ignored(): void
    {
        $parsed = $this->parse($this->migration(
            '',
            "    public function down(): void {\n".$this->table('            $table->unique(\'email\');')."\n    }",
        ));

        self::assertSame([], $parsed->operations);
        self::assertSame(0, $parsed->detected);
    }

    public function test_extra_members_are_reviewed_without_blocking(): void
    {
        $parsed = $this->parse($this->migration(
            $this->table('            $table->unique(\'email\');'),
            "    public \$withinTransaction = false;\n    public function shouldRun(): bool { return true; }",
        ));

        self::assertFalse($parsed->blocksProbes);
        self::assertSame(['unsupported_member', 'unsupported_member'], $this->reasons($parsed));
        self::assertCount(1, $parsed->operations);
    }

    public function test_connection_declarations_are_collected(): void
    {
        $parsed = $this->parse($this->migration(
            "        Schema::connection('reporting')->table('users', function (Blueprint \$table) {\n            \$table->unique('email');\n        });",
            "    protected \$connection = 'mysql';",
        ));

        self::assertSame([['reporting', 10], ['mysql', 14]], array_map(fn ($d) => [$d->name, $d->line], $parsed->connections));
        self::assertCount(1, $parsed->operations, 'the policy, not the parser, decides about connections');
    }

    public function test_computed_and_null_connection_properties(): void
    {
        $computed = $this->parse($this->migration('', "    protected \$connection = self::NAME;"));
        $null = $this->parse($this->migration('', '    protected $connection = null;'));

        self::assertSame([null], array_map(fn ($d) => $d->name, $computed->connections));
        self::assertSame([], $null->connections);
    }

    public function test_schema_create_is_an_operation_but_schema_drop_blocks(): void
    {
        $create = $this->parse($this->migration("        Schema::create('teams', function (Blueprint \$table) {\n            \$table->id();\n        });"));
        $dynamic = $this->parse($this->migration("        Schema::create(\$name, function (Blueprint \$table) {\n            \$table->id();\n        });"));
        $drop = $this->parse($this->migration("        Schema::dropIfExists('teams');"));

        self::assertFalse($create->blocksProbes);
        self::assertSame([], $this->reasons($create));
        self::assertInstanceOf(CreateTable::class, $create->operations[0]);
        self::assertSame(['teams'], $create->createdTables);
        self::assertSame([1, 1], [$create->detected, $create->supported]);

        self::assertSame(['schema_operation'], $this->reasons($dynamic));
        self::assertTrue($drop->blocksProbes);
    }

    public function test_files_that_are_not_one_anonymous_migration_are_unsupported(): void
    {
        $named = "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nclass CreateUsers extends Migration { public function up() {} }\n";
        $other = "<?php\nreturn new class extends \\Some\\Other\\Base { public function up(): void {} };\n";
        $trait = $this->migration('', '    use SomeTrait;');

        foreach ([$named, $other, $trait] as $source) {
            $parsed = $this->parse($source);
            self::assertTrue($parsed->blocksProbes);
            self::assertSame(['unsupported_file'], $this->reasons($parsed));
        }
    }

    public function test_a_migration_without_up_is_reviewed(): void
    {
        $parsed = $this->parse("<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {};\n");

        self::assertSame(['no_up_method'], $this->reasons($parsed));
    }

    public function test_invalid_php_is_a_parse_failure(): void
    {
        $this->expectException(ParseFailure::class);

        $this->parse("<?php\nreturn new class extends Migration { public function up( {} };\n");
    }
}
