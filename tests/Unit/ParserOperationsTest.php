<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Unit;

use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\ForeignKey;
use IsmailElbery\MigrationDataCheck\Data\Operation;
use IsmailElbery\MigrationDataCheck\Data\RenameColumn;
use IsmailElbery\MigrationDataCheck\Data\UniqueIndex;
use IsmailElbery\MigrationDataCheck\Parsing\MigrationParser;
use IsmailElbery\MigrationDataCheck\Parsing\ParsedMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The v0.2 shapes: composite and primary keys, integer and enum changes, foreign keys, new columns. */
final class ParserOperationsTest extends TestCase
{
    private function parse(string ...$statements): ParsedMigration
    {
        $body = implode("\n", array_map(fn ($s) => '            '.$s, $statements));

        return (new MigrationParser)->parse(<<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\DB;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::table('users', function (Blueprint \$table) {
        {$body}
                });
            }
        };
        PHP, 'database/migrations/x.php');
    }

    /** The single operation of a one-statement migration, with no findings. */
    private function only(string $statement): Operation
    {
        $parsed = $this->parse($statement);

        self::assertSame([], array_map(fn ($f) => $f->reason, $parsed->findings), $statement);
        self::assertCount(1, $parsed->operations, $statement);

        return $parsed->operations[0];
    }

    /** @return list<string|null> */
    private function reasons(string ...$statements): array
    {
        return array_map(fn ($f) => $f->reason, $this->parse(...$statements)->findings);
    }

    public function test_decimal_change(): void
    {
        $change = $this->only("\$table->decimal('amount', 10, 3)->nullable()->comment('x')->change();");
        self::assertInstanceOf(ColumnChange::class, $change);
        self::assertSame(['decimal', 10, 3, true], [$change->type, $change->precision, $change->scale, $change->nullable]);

        $defaults = $this->only("\$table->decimal('amount')->change();");
        self::assertSame([8, 2, false], [$defaults->precision, $defaults->scale, $defaults->nullable], "Laravel's defaults");

        self::assertSame(['unsupported_modifier'], $this->reasons("\$table->decimal('amount', 5, 6)->change();"), 'scale above precision');
        self::assertSame(['unsupported_modifier'], $this->reasons("\$table->decimal('amount', 66, 2)->change();"), 'beyond MySQL');
        self::assertSame(['unsupported_modifier'], $this->reasons("\$table->decimal('amount', 10, 2)->unsigned()->change();"));
        self::assertSame(['unsupported_change'], $this->reasons("\$table->float('amount')->change();"));
    }

    public function test_rename_column(): void
    {
        $parsed = $this->parse("\$table->renameColumn('email', 'contact_email');");
        $rename = $parsed->operations[0];

        self::assertInstanceOf(RenameColumn::class, $rename);
        self::assertSame(['users', 'email', 'contact_email'], [$rename->table, $rename->column, $rename->to]);
        self::assertSame([], $parsed->touched, 'a rename does not change any definition');
        self::assertSame([], $parsed->findings);

        self::assertSame(['dynamic_value'], $this->reasons("\$table->renameColumn('email', \$to);"), 'which column changes is unknown: the file is blocked');
        self::assertSame(['same_column_modified_twice', 'same_column_modified_twice'],
            $this->reasons("\$table->renameColumn('email', 'contact_email');", "\$table->unique('contact_email');"),
            'in one closure the order Laravel runs them in is not modeled');
    }

    public function test_composite_unique_and_primary_keys(): void
    {
        $unique = $this->only("\$table->unique(['email', 'team_id']);");
        self::assertInstanceOf(UniqueIndex::class, $unique);
        self::assertSame([['email', 'team_id'], 'email, team_id', false], [$unique->columns, $unique->column, $unique->primary]);

        $primary = $this->only("\$table->primary('uuid');");
        self::assertInstanceOf(UniqueIndex::class, $primary);
        self::assertSame([['uuid'], true], [$primary->columns, $primary->primary]);

        self::assertSame([], $this->reasons("\$table->unique('email', 'custom_name');"), 'a literal name is analyzed');
        self::assertSame(['unique_with_options'], $this->reasons("\$table->unique('email', 'custom_name', 'hash');"));
        self::assertSame(['unique_with_options'], $this->reasons("\$table->unique('email')->nullsNotDistinct();"));
        self::assertSame(['unique_with_options'], $this->reasons("\$table->unique(['email', 'EMAIL']);"));
        self::assertSame([], $this->reasons("\$table->primary('id', 'pk_name');"));
        self::assertSame(['index'], $this->reasons("\$table->primary('id', 'pk_name', 'hash');"));
    }

    /** @return iterable<string, array{string, string, bool, bool, bool, array<string, mixed>}> */
    public static function integerChanges(): iterable
    {
        yield 'plain' => ["\$table->integer('age')->change();", 'integer', false, false, false, []];
        yield 'unsigned method' => ["\$table->unsignedTinyInteger('age')->nullable()->change();", 'unsignedTinyInteger', true, false, true, ['nullable' => true]];
        yield 'unsigned modifier' => ["\$table->smallInteger('age')->unsigned()->default(0)->change();", 'smallInteger', true, false, false, ['default' => 0]];
        yield 'positional flags' => ["\$table->bigInteger('id', true, true)->change();", 'bigInteger', true, true, false, []];
        yield 'autoIncrement modifier' => ["\$table->unsignedBigInteger('id')->autoIncrement()->change();", 'unsignedBigInteger', true, true, false, []];
    }

    #[DataProvider('integerChanges')]
    public function test_integer_changes(string $statement, string $type, bool $unsigned, bool $autoIncrement, bool $nullable, array $modifiers): void
    {
        $op = $this->only($statement);

        self::assertInstanceOf(ColumnChange::class, $op);
        self::assertTrue($op->isInteger());
        self::assertSame([$type, $unsigned, $autoIncrement, $nullable, $modifiers], [$op->type, $op->unsigned, $op->autoIncrement, $op->nullable, $op->modifiers]);
    }

    public function test_integer_changes_with_unsupported_parts_are_reviewed(): void
    {
        self::assertSame(['unsupported_modifier'], $this->reasons("\$table->integer('age')->charset('utf8mb4')->change();"));
        self::assertSame(['unsupported_modifier'], $this->reasons("\$table->integer('age', \$auto)->change();"));
        self::assertSame(['unsupported_modifier'], $this->reasons("\$table->unsignedInteger('age', false, true)->change();"));
    }

    public function test_enum_changes(): void
    {
        $op = $this->only("\$table->enum('status', ['active', 'inactive', 'active'])->default('active')->change();");

        self::assertInstanceOf(ColumnChange::class, $op);
        self::assertSame(['enum', ['active', 'inactive'], false, ['default' => 'active']], [$op->type, $op->allowed, $op->nullable, $op->modifiers]);

        self::assertSame(['dynamic_value'], $this->reasons("\$table->enum('status', \$values)->change();"));
        self::assertSame(['dynamic_value'], $this->reasons("\$table->enum('status', [])->change();"));
    }

    public function test_foreign_keys_in_either_order_with_actions(): void
    {
        foreach ([
            "\$table->foreign('team_id')->references('id')->on('teams');",
            "\$table->foreign('team_id')->on('teams')->references('id')->cascadeOnDelete();",
            "\$table->foreign(['team_id'], 'users_team_fk')->references(['id'])->on('teams')->onDelete('set null');",
        ] as $statement) {
            $op = $this->only($statement);
            self::assertInstanceOf(ForeignKey::class, $op);
            self::assertSame([['team_id'], 'teams', ['id']], [$op->columns, $op->parentTable, $op->parentColumns], $statement);
        }

        $composite = $this->only("\$table->foreign(['a', 'b'])->references(['x', 'y'])->on('parents');");
        self::assertSame([['a', 'b'], ['x', 'y']], [$composite->columns, $composite->parentColumns]);

        self::assertSame(['foreign_key'], $this->reasons("\$table->foreign('team_id')->references('id');"));
        self::assertSame(['foreign_key'], $this->reasons("\$table->foreign(['a', 'b'])->references('id')->on('parents');"));
        self::assertSame(['foreign_key'], $this->reasons("\$table->foreign('team_id')->references('id')->on('teams')->deferrable();"));
    }

    /** @return iterable<string, array{string, string, string, bool, bool, mixed, bool, ?array}> */
    public static function newColumns(): iterable
    {
        yield 'NOT NULL string' => ["\$table->string('slug');", 'string', 'slug', false, false, null, false, null];
        yield 'nullable with neutral modifiers' => ["\$table->string('bio', 500)->nullable()->comment('x')->after('email');", 'string', 'bio', true, false, null, false, null];
        yield 'unique with default' => ["\$table->string('code')->default('n/a')->unique();", 'string', 'code', false, true, 'n/a', true, null];
        yield 'default(null) is no default' => ["\$table->string('code')->nullable()->default(null);", 'string', 'code', true, false, null, false, null];
        yield 'boolean default' => ["\$table->boolean('active')->default(true);", 'boolean', 'active', false, true, true, false, null];
        yield 'useCurrent' => ["\$table->timestamp('seen_at')->useCurrent();", 'timestamp', 'seen_at', false, true, null, false, null];
        yield 'decimal arguments' => ["\$table->decimal('price', 8, 2)->default(0);", 'decimal', 'price', false, true, 0, false, null];
        yield 'enum list' => ["\$table->enum('state', ['a', 'b']);", 'enum', 'state', false, false, null, false, null];
        yield 'constrained by convention' => ["\$table->foreignId('team_id')->constrained()->cascadeOnDelete();", 'foreignId', 'team_id', false, false, null, false, ['teams', 'id']];
        yield 'constrained irregular plural' => ["\$table->foreignId('person_id')->nullable()->constrained();", 'foreignId', 'person_id', true, false, null, false, ['people', 'id']];
        yield 'constrained explicit' => ["\$table->foreignUuid('account_uuid')->constrained('accounts', 'uuid');", 'foreignUuid', 'account_uuid', false, false, null, false, ['accounts', 'uuid']];
        yield 'foreignId without constraint' => ["\$table->foreignId('legacy_id');", 'foreignId', 'legacy_id', false, false, null, false, null];
    }

    #[DataProvider('newColumns')]
    public function test_new_columns(string $statement, string $type, string $column, bool $nullable, bool $hasDefault, mixed $default, bool $unique, ?array $references): void
    {
        $op = $this->only($statement);

        self::assertInstanceOf(AddColumn::class, $op);
        self::assertSame(
            [$type, $column, $nullable, $hasDefault, $default, $unique, $references],
            [$op->type, $op->column, $op->nullable, $op->hasDefault, $op->default, $op->unique, $op->references],
        );
    }

    public function test_new_columns_outside_the_supported_shapes_are_reviewed(): void
    {
        foreach ([
            "\$table->string('uuid')->default(DB::raw('(UUID())'));",
            "\$table->string('full')->virtualAs('concat(a, b)');",
            "\$table->string('code')->unique('custom_name');",
            "\$table->integer('n', true);",
            "\$table->string('slug')->constrained();",
            "\$table->foreignId('team_id')->references('id')->on('teams');",
            "\$table->id();",
            "\$table->morphs('owner');",
        ] as $statement) {
            self::assertSame(['new_column'], $this->reasons($statement), $statement);
        }

        self::assertSame(['convention_foreign_key'], $this->reasons("\$table->foreignIdFor(Team::class)->constrained();"));
    }

    public function test_nullable_helpers_add_their_columns(): void
    {
        $parsed = $this->parse('$table->timestamps();', "\$table->softDeletes('archived_at');", '$table->rememberToken();');

        self::assertSame([], $parsed->findings);
        self::assertSame(['created_at', 'updated_at', 'archived_at', 'remember_token'], array_map(fn ($op) => $op->column, $parsed->operations));
        self::assertTrue($parsed->operations[0]->nullable);
        self::assertSame([3, 3], [$parsed->detected, $parsed->supported], 'counted per statement');
    }

    public function test_a_column_touched_by_two_statements_is_deferred(): void
    {
        $parsed = $this->parse("\$table->string('slug');", "\$table->unique('slug');", "\$table->unique(['email', 'slug']);");

        self::assertSame([], $parsed->operations);
        self::assertSame(['same_column_modified_twice', 'same_column_modified_twice', 'same_column_modified_twice'], array_map(fn ($f) => $f->reason, $parsed->findings));
        self::assertSame(3, $parsed->deferred);
    }

    public function test_a_foreign_key_on_a_changed_column_is_deferred(): void
    {
        $parsed = $this->parse("\$table->unsignedBigInteger('team_id')->change();", "\$table->foreign('team_id')->references('id')->on('teams');");

        self::assertSame([], $parsed->operations);
        self::assertSame(2, $parsed->deferred);
    }
}
