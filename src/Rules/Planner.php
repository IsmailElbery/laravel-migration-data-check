<?php

namespace IsmailElbery\MigrationDataCheck\Rules;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\ColumnChange;
use IsmailElbery\MigrationDataCheck\Data\ColumnMetadata;
use IsmailElbery\MigrationDataCheck\Data\CreateTable;
use IsmailElbery\MigrationDataCheck\Data\ForeignKey;
use IsmailElbery\MigrationDataCheck\Data\IntegerType;
use IsmailElbery\MigrationDataCheck\Data\Operation;
use IsmailElbery\MigrationDataCheck\Data\RenameColumn;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;
use IsmailElbery\MigrationDataCheck\Data\TableMetadata;
use IsmailElbery\MigrationDataCheck\Data\UniqueIndex;
use IsmailElbery\MigrationDataCheck\Dialect\Dialect;
use IsmailElbery\MigrationDataCheck\Inspection\Check;
use IsmailElbery\MigrationDataCheck\Inspection\Identifier;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use IsmailElbery\MigrationDataCheck\Inspection\Plan;

/**
 * Turns supported operations into checks, using metadata read before the
 * snapshot. An operation the existing schema does not support becomes a
 * DC011 REVIEW finding and is skipped.
 *
 *   unique / primary            DC001, DC002 (primary)
 *   string(...)->change()       DC002, DC003, DC004
 *   <integer>(...)->change()    DC002, DC006, DC004
 *   enum(...)->change()         DC002, DC007, DC004
 *   decimal(...)->change()      DC002, DC009, DC004
 *   foreign(...)->on(...)       DC005
 *   new column                  DC008, DC005 (constrained)
 */
final class Planner
{
    private MetadataReader $reader;

    private Dialect $dialect;

    private StrictMode $mode;

    /** @var array<string, string> tables to fingerprint */
    private array $tables = [];

    /** @var array<string, true> tables an earlier pending migration creates: empty at deploy time */
    private array $newTables = [];

    /**
     * Columns renamed by earlier pending migrations: table => lowercase name
     * in the migration => the column's name in the database, or null when the
     * name no longer exists. Checks capture the database names when planned.
     *
     * @var array<string, array<string, string|null>>
     */
    private array $renames = [];

    public function __construct(private readonly Probes $probes = new Probes) {}

    /**
     * @param  list<Operation>  $operations
     * @param  list<string>  $newTables  tables created by earlier pending migrations
     * @param  array<string, array<string, string|null>>  $renames  columns renamed by earlier pending migrations
     */
    public function plan(array $operations, MetadataReader $reader, Dialect $dialect, StrictMode $mode, array $newTables = [], array $renames = []): Plan
    {
        $this->renames = $renames;
        $this->reader = $reader;
        $this->dialect = $dialect;
        $this->mode = $mode;
        $this->tables = [];
        $this->newTables = array_fill_keys($newTables, true);

        $checks = $findings = [];
        $skipped = 0;

        foreach ($operations as $op) {
            $tables = $this->tables;

            if (isset($this->newTables[$op->table]) && ! $op instanceof CreateTable) {
                // An empty table: no existing row can conflict.
                $checks[] = new Check($this->ruleOf($op)->value, $op->line, fn () => []);

                continue;
            }

            try {
                $planned = match (true) {
                    $op instanceof UniqueIndex => $this->unique($op),
                    $op instanceof ColumnChange => $this->change($op),
                    $op instanceof ForeignKey => $this->foreignKey($op),
                    $op instanceof AddColumn => $this->addColumn($op),
                    $op instanceof CreateTable => $this->createTable($op),
                    $op instanceof RenameColumn => $this->renameColumn($op),
                };
            } catch (Skip $skip) {
                $this->tables = $tables;
                $findings[] = $skip->finding;
                $skipped++;

                continue;
            }

            array_push($checks, ...$planned);
        }

        return new Plan($checks, $findings, array_values($this->tables), $skipped);
    }

    // ---------------------------------------------------------------- operations

    /** @return list<Check> */
    private function unique(UniqueIndex $op): array
    {
        $table = $this->table($op, $op->table);
        $columns = [];

        foreach ($op->columns as $name) {
            $column = $this->column($op, $table, $op->table, $name);
            if (! $this->dialect->indexable($column)) {
                throw Skip::schema('unsupported_type', $op);
            }
            $columns[$name] = $column;
        }

        if ($op->primary && array_filter($this->reader->indexes($op->table), fn ($i) => $i['primary']) !== []) {
            throw Skip::schema('primary_key_exists', $op);
        }

        $collation = count($columns) === 1 ? reset($columns)->collation : null;
        $physical = $this->physicalAll($op->table, $op->columns);
        $checks = [new Check(Rule::UniqueDuplicate->value, $op->line, fn (Connection $db) => $this->probes->hasDuplicates($db, $op->table, $physical)
            ? [Findings::duplicate($op, $collation)]
            : [])];

        $nullable = $this->physicalAll($op->table, array_keys(array_filter($columns, fn (ColumnMetadata $c) => $c->nullable)));

        if ($op->primary && $nullable !== []) {
            $checks[] = new Check(Rule::NotNullViolation->value, $op->line, fn (Connection $db) => $this->probes->hasNulls($db, $op->table, $nullable)
                ? [Findings::nulls($op, $this->mode)]
                : []);
        }

        return $checks;
    }

    /** @return list<Check> */
    private function change(ColumnChange $op): array
    {
        $table = $this->table($op, $op->table);
        $column = $this->column($op, $table, $op->table, $op->column);

        $typeChecks = match (true) {
            $op->type === 'string' => $this->stringChecks($op, $column),
            $op->type === 'enum' => $this->enumChecks($op, $column),
            $op->type === 'decimal' => $this->decimalChecks($op, $column),
            $op->isInteger() => $this->integerChecks($op, $column),
        };

        $checks = [];
        $physical = $this->physicalName($op->table, $op->column);

        if (! $op->nullable) {
            $checks[] = new Check(Rule::NotNullViolation->value, $op->line, fn (Connection $db) =>
                // A column that is already NOT NULL cannot hold NULL rows: no query needed.
                $column->nullable && $this->probes->hasNulls($db, $op->table, $physical)
                    ? [Findings::nulls($op, $this->mode)]
                    : []);
        }

        array_push($checks, ...$typeChecks);

        $dropped = $this->dialect->attributesDroppedBy($op, $column);
        $checks[] = new Check(Rule::ChangeDropsAttributes->value, $op->line, fn () => $dropped === []
            ? []
            : [Findings::dropsAttributes($op, $dropped)]);

        return $checks;
    }

    /** @return list<Check> */
    private function stringChecks(ColumnChange $op, ColumnMetadata $column): array
    {
        if (! $this->dialect->resizableString($column)) {
            throw Skip::schema('unsupported_type', $op);
        }

        $this->rejectConversion($op, $column);

        // No length (text, or varchar without a limit on PostgreSQL): any value may be too long.
        if ($column->length !== null && $op->length >= $column->length) {
            return [];
        }

        $physical = $this->physicalName($op->table, $op->column);

        return [new Check(Rule::VarcharTruncation->value, $op->line, function (Connection $db) use ($op, $physical) {
            if ($this->probes->exceedsLength($db, $op->table, $physical, $op->length)) {
                return [Findings::truncation($op, $op->length, $this->mode)];
            }

            return $this->probes->exceedsLengthWithSpaces($db, $op->table, $physical, $op->length)
                ? [Findings::trailingSpaces($op, $op->length, $this->dialect->label())]
                : [];
        })];
    }

    /** @return list<Check> */
    private function integerChecks(ColumnChange $op, ColumnMetadata $column): array
    {
        $from = IntegerType::fromDataType($column->type);
        [$to, $unsigned] = $this->dialect->integerTarget($op);

        if ($from === null) {
            throw Skip::schema('unsupported_type', $op);
        }

        if ($to->contains($from, $column->unsigned, $unsigned)) {
            return [];
        }

        [$min, $max] = $to->range($unsigned);
        $type = $to->value.($unsigned ? ' unsigned' : '');
        $physical = $this->physicalName($op->table, $op->column);

        return [new Check(Rule::IntegerOutOfRange->value, $op->line, fn (Connection $db) => $this->probes->outOfRange($db, $op->table, $physical, $min, $max)
            ? [Findings::outOfRange($op, $type, $this->mode)]
            : [])];
    }

    /** @return list<Check> */
    private function decimalChecks(ColumnChange $op, ColumnMetadata $column): array
    {
        if ($column->type !== 'decimal') {
            throw Skip::schema('unsupported_type', $op);
        }

        // Unknown precision or scale (numeric without limits on PostgreSQL): assume nothing fits.
        $integerDigitsFit = $column->precision !== null && $column->scale !== null
            && $op->precision - $op->scale >= $column->precision - $column->scale;
        $scaleFits = $column->scale !== null && $op->scale >= $column->scale;

        if ($integerDigitsFit && $scaleFits) {
            return [];
        }

        $physical = $this->physicalName($op->table, $op->column);

        return [new Check(Rule::DecimalOutOfRange->value, $op->line, function (Connection $db) use ($op, $scaleFits, $physical) {
            // Rounding up can add a digit (999999.995 to 1000000.00), so the
            // overflow check rounds first, as the server does.
            if ($this->probes->decimalOverflows($db, $op->table, $physical, $op->precision, $op->scale)) {
                return [Findings::decimalOutOfRange($op, $this->mode)];
            }

            return ! $scaleFits && $this->probes->decimalRounds($db, $op->table, $physical, $op->scale)
                ? [Findings::decimalRounded($op)]
                : [];
        })];
    }

    /** @return list<Check> */
    private function enumChecks(ColumnChange $op, ColumnMetadata $column): array
    {
        if (! $this->dialect->supportsEnumChange()) {
            throw Skip::schema('enum_not_supported', $op);
        }

        if (! in_array($column->type, ['varchar', 'char', 'enum'], true)) {
            throw Skip::schema('unsupported_type', $op);
        }

        $this->rejectConversion($op, $column);

        // Values are compared under the new column's collation, while the
        // probes use the current one: both must be the same.
        if (! $op->restates('collation') && $column->collation !== $column->table->collation) {
            throw Skip::schema('charset_conversion', $op);
        }

        $physical = $this->physicalName($op->table, $op->column);

        return [new Check(Rule::EnumValueNotAllowed->value, $op->line, function (Connection $db) use ($op, $physical) {
            if ($this->probes->notInEnum($db, $op->table, $physical, $op->allowed)) {
                return [Findings::enumNotAllowed($op, $this->mode)];
            }

            return $this->probes->notExactlyInEnum($db, $op->table, $physical, $op->allowed)
                ? [Findings::enumNormalized($op)]
                : [];
        })];
    }

    /** @return list<Check> */
    private function foreignKey(ForeignKey $op): array
    {
        $table = $this->table($op, $op->table);
        $children = array_map(fn (string $c) => $this->column($op, $table, $op->table, $c), $op->columns);
        $childNames = $this->physicalAll($op->table, $op->columns);

        if (isset($this->newTables[$op->parentTable])) {
            // The parent will be empty: every complete key is an orphan.
            return [new Check(Rule::ForeignKeyOrphans->value, $op->line, fn (Connection $db) => $this->probes->hasNonNull($db, $op->table, $childNames)
                ? [Findings::foreignKey($op, $op->parentTable, 'orphans')]
                : [])];
        }

        $parents = $this->parentColumns($op, $op->parentTable, $op->parentColumns);
        $parentNames = $this->physicalAll($op->parentTable, $op->parentColumns);
        $structural = $this->structuralCheck($op, $children, $parents, $op->parentTable, $op->parentColumns);

        if ($this->incompatible($children, $parents)) {
            // The failure is certain, and comparing the columns may not even
            // be valid SQL (PostgreSQL has no bigint = varchar operator).
            return [$structural];
        }

        return [
            $structural,
            new Check(Rule::ForeignKeyOrphans->value, $op->line, fn (Connection $db) => $this->probes->hasOrphans($db, $op->table, $childNames, $op->parentTable, $parentNames)
                ? [Findings::foreignKey($op, $op->parentTable, 'orphans')]
                : []),
        ];
    }

    /** @return list<Check> */
    private function addColumn(AddColumn $op): array
    {
        $table = $this->table($op, $op->table);

        if ($this->columnExists($op->table, $op->column, $table)) {
            throw Skip::schema('column_exists', $op);
        }

        // What existing rows will hold: [kind, key value, description].
        $fill = match (true) {
            $op->hasDefault => ['default', is_bool($op->default) ? (int) $op->default : $op->default],
            $op->nullable => ['null', null],
            default => $this->dialect->implicitFill($op),
        };

        if ($fill === null) {
            throw new Skip(Findings::unsupportedSyntax('new_column', $op->line, $op->table, $op->column));
        }

        $checks = [];

        $emptyParent = $op->references !== null && isset($this->newTables[$op->references[0]]);

        if ($op->references !== null && ! $emptyParent) {
            [$parent, $parentColumn] = $op->references;
            $parents = $this->parentColumns($op, $parent, [$parentColumn]);
            $child = $this->dialect->addedColumn($op, $table);

            if ($child !== null) {
                $checks[] = $this->structuralCheck($op, [$child], $parents, $parent, [$parentColumn]);
            }
        }

        if ($fill[0] === 'null') {
            // Existing rows get NULL: never a duplicate, never an orphan. A
            // check settled by the definition alone still counts as run.
            $checks[] = new Check(Rule::NewColumnOnExistingRows->value, $op->line, fn () => []);

            return $checks;
        }

        $parentKey = $op->references === null ? null : $this->physicalName($op->references[0], $op->references[1]);

        $checks[] = new Check(Rule::NewColumnOnExistingRows->value, $op->line, function (Connection $db) use ($op, $fill, $emptyParent, $parentKey) {
            if (! $this->probes->hasRows($db, $op->table)) {
                return [];
            }

            $kind = $fill[0];
            $key = $fill[1] ?? null;

            if ($kind === 'fails') {
                return [Findings::newColumn($op, 'invalid_implicit_value')];
            }

            if ($kind === 'null_rows') {
                return [Findings::newColumn($op, 'null_rows')];
            }

            if ($op->unique && $this->probes->hasRows($db, $op->table, 2)) {
                return [Findings::newColumn($op, 'duplicate_fill')];
            }

            if ($op->references !== null && ($emptyParent || ((is_int($key) || is_string($key))
                && ! $this->probes->parentHasKey($db, $op->references[0], (string) $parentKey, $key)))) {
                return [Findings::newColumn($op, 'missing_parent_key')];
            }

            return match ($kind) {
                'zero_timestamp' => [Findings::newColumn($op, 'zero_timestamp')],
                'implicit' => [Findings::newColumn($op, 'implicit_default', $fill[2] ?? null)],
                default => [],
            };
        });

        return $checks;
    }

    /** @return list<Check> */
    private function createTable(CreateTable $op): array
    {
        if (! Identifier::valid($op->table)) {
            throw Skip::schema('invalid_identifier', $op);
        }

        if ($this->reader->table($op->table) !== null) {
            throw Skip::schema('table_exists', $op);
        }

        // Settled by the catalog alone: the new table holds no existing rows.
        return [new Check(Rule::UnsupportedSchema->value, $op->line, fn () => [])];
    }

    /**
     * A rename never fails on the data: the column must exist and the new
     * name must be free (MySQL 1060, PostgreSQL 42701). No query.
     *
     * @return list<Check>
     */
    private function renameColumn(RenameColumn $op): array
    {
        $table = $this->table($op, $op->table);
        $this->column($op, $table, $op->table, $op->column);

        if (! Identifier::valid($op->to)) {
            throw Skip::schema('invalid_identifier', $op);
        }

        if ($this->columnExists($op->table, $op->to, $table)) {
            throw Skip::schema('column_exists', $op);
        }

        return [new Check(Rule::UnsupportedSchema->value, $op->line, fn () => [])];
    }

    // ---------------------------------------------------------------- shared

    private function ruleOf(Operation $op): Rule
    {
        return match (true) {
            $op instanceof UniqueIndex => Rule::UniqueDuplicate,
            $op instanceof ColumnChange => Rule::NotNullViolation,
            $op instanceof ForeignKey => Rule::ForeignKeyOrphans,
            $op instanceof RenameColumn => Rule::UnsupportedSchema,
            default => Rule::NewColumnOnExistingRows,
        };
    }

    /**
     * Certain failures read from metadata alone: incompatible column types,
     * and a parent key the server will not accept. Runs no query.
     *
     * @param  list<ColumnMetadata>  $children
     * @param  list<ColumnMetadata>  $parents
     * @param  list<string>  $parentColumns
     */
    private function structuralCheck(Operation $op, array $children, array $parents, string $parent, array $parentColumns): Check
    {
        $incompatible = $this->incompatible($children, $parents);
        $keyed = $this->parentKeyAccepted($parent, $parentColumns);

        return new Check(Rule::ForeignKeyOrphans->value, $op->line, fn () => match (true) {
            $incompatible => [Findings::foreignKey($op, $parent, 'incompatible_types')],
            ! $keyed => [Findings::foreignKey($op, $parent, 'parent_not_unique')],
            default => [],
        });
    }

    /**
     * @param  list<ColumnMetadata>  $children
     * @param  list<ColumnMetadata>  $parents
     */
    private function incompatible(array $children, array $parents): bool
    {
        foreach ($children as $i => $child) {
            if ($this->dialect->foreignKeyTypesCompatible($child, $parents[$i]) === false) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $columns */
    private function parentKeyAccepted(string $parent, array $columns): bool
    {
        $unique = $this->reader->requiresUniqueParentKey();
        $wanted = array_map('strtolower', $this->physicalAll($parent, $columns));
        $sortedWanted = $wanted;
        sort($sortedWanted);

        foreach ($this->reader->indexes($parent) as $index) {
            $have = array_map('strtolower', $index['columns']);

            if ($unique && ($index['primary'] || $index['unique'])) {
                $sortedHave = $have;
                sort($sortedHave);
                if ($sortedHave === $sortedWanted) {
                    return true;
                }
            }

            // Without the restriction, any index whose leading columns are the key is accepted.
            if (! $unique && array_slice($have, 0, count($wanted)) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $columns
     * @return list<ColumnMetadata>
     */
    private function parentColumns(Operation $op, string $parent, array $columns): array
    {
        try {
            $table = $this->table($op, $parent);

            return array_map(fn (string $c) => $this->column($op, $table, $parent, $c), $columns);
        } catch (Skip) {
            throw Skip::schema('parent_unknown', $op);
        }
    }

    private function rejectConversion(ColumnChange $op, ColumnMetadata $column): void
    {
        $converts = ($op->restates('charset') && strcasecmp((string) $op->modifiers['charset'], (string) $column->charset) !== 0)
            || ($op->restates('collation') && strcasecmp((string) $op->modifiers['collation'], (string) $column->collation) !== 0);

        if ($converts) {
            throw Skip::schema('charset_conversion', $op);
        }
    }

    private function table(Operation $op, string $name): TableMetadata
    {
        if (! Identifier::valid($name)) {
            throw Skip::schema('invalid_identifier', $op);
        }

        $table = $this->reader->table($name);

        if ($table === null) {
            throw Skip::schema('missing_table', $op);
        }

        if (($reason = $this->dialect->unsupportedTable($table)) !== null) {
            throw Skip::schema($reason, $op);
        }

        $this->tables[$name] = $name;

        return $table;
    }

    private function column(Operation $op, TableMetadata $table, string $tableName, string $name): ColumnMetadata
    {
        if (! Identifier::valid($name)) {
            throw Skip::schema('invalid_identifier', $op);
        }

        $physical = $this->physicalName($tableName, $name);
        $column = $physical === null ? null : $this->reader->column($tableName, $physical, $table);

        return match (true) {
            $column === null => throw Skip::schema('missing_column', $op),
            $column->isGenerated => throw Skip::schema('generated_column', $op),
            default => $column,
        };
    }

    /** The column's name in the database, or null when an earlier rename took the name away. */
    private function physicalName(string $table, string $column): ?string
    {
        $map = $this->renames[$table] ?? [];
        $key = strtolower($column);

        return array_key_exists($key, $map) ? $map[$key] : $column;
    }

    /**
     * Names already resolved by column(), so none is null.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function physicalAll(string $table, array $columns): array
    {
        return array_map(fn (string $c) => (string) $this->physicalName($table, $c), $columns);
    }

    private function columnExists(string $table, string $column, TableMetadata $metadata): bool
    {
        $physical = $this->physicalName($table, $column);

        return $physical !== null && $this->reader->column($table, $physical, $metadata) !== null;
    }
}
