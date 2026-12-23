<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

/**
 * Compares the inspected database ("actual") with one built from the
 * migration files ("expected"). Pure: no database access.
 *
 * Matching:
 *   tables, columns    by lowercase name
 *   indexes            by kind and columns, not by name (a renamed index is not drift)
 *   foreign keys       by columns and what they reference; actions are compared
 */
final class Comparator
{
    /** Order of objects within a table in the report. */
    private const OBJECT_ORDER = ['table' => 0, 'column' => 1, 'index' => 2, 'foreign_key' => 3];

    /**
     * @param  list<string>  $ignore  table names or shell patterns ("telescope_*"), case-insensitive
     * @return list<Difference>
     */
    public function compare(Schema $actual, Schema $expected, array $ignore = []): array
    {
        $differences = [];

        foreach ($actual->tables as $key => $table) {
            if (self::ignored($key, $ignore)) {
                continue;
            }

            if (! isset($expected->tables[$key])) {
                $differences[] = new Difference(Difference::EXTRA, 'table', $table->name, description: 'not created by any migration');

                continue;
            }

            array_push($differences, ...$this->table($table, $expected->tables[$key]));
        }

        foreach ($expected->tables as $key => $table) {
            if (! isset($actual->tables[$key]) && ! self::ignored($key, $ignore)) {
                $differences[] = new Difference(Difference::MISSING, 'table', $table->name, description: 'created by the migrations, absent here');
            }
        }

        usort($differences, fn (Difference $a, Difference $b) => [strtolower($a->table), self::OBJECT_ORDER[$a->object], strtolower((string) $a->name)]
            <=> [strtolower($b->table), self::OBJECT_ORDER[$b->object], strtolower((string) $b->name)]);

        return $differences;
    }

    /** @return list<Difference> */
    private function table(TableSchema $actual, TableSchema $expected): array
    {
        $differences = [];

        $attributes = $details = [];
        foreach (array_unique([...array_keys($actual->attributes), ...array_keys($expected->attributes)]) as $attribute) {
            $a = $actual->attributes[$attribute] ?? null;
            $e = $expected->attributes[$attribute] ?? null;
            if ($a !== $e) {
                $attributes[] = $attribute;
                $details[$attribute] = ['actual' => $a, 'expected' => $e];
            }
        }
        if ($attributes !== []) {
            $differences[] = new Difference(Difference::DIFFERENT, 'table', $actual->name, null, $attributes, $details);
        }

        foreach ($actual->columns as $key => $column) {
            $differences[] = isset($expected->columns[$key])
                ? $this->column($actual->name, $column, $expected->columns[$key])
                : new Difference(Difference::EXTRA, 'column', $actual->name, $column->name, details: ['type' => ['actual' => $column->type, 'expected' => null]]);
        }
        foreach ($expected->columns as $key => $column) {
            if (! isset($actual->columns[$key])) {
                $differences[] = new Difference(Difference::MISSING, 'column', $actual->name, $column->name, details: ['type' => ['actual' => null, 'expected' => $column->type]]);
            }
        }

        array_push($differences, ...$this->indexes($actual, $expected));
        array_push($differences, ...$this->foreignKeys($actual, $expected));

        return array_values(array_filter($differences));
    }

    private function column(string $table, ColumnSchema $actual, ColumnSchema $expected): ?Difference
    {
        $attributes = $details = [];

        $compare = function (string $attribute, string|bool|null $a, string|bool|null $e, bool $printable) use (&$attributes, &$details) {
            if ($a === $e) {
                return;
            }
            $attributes[] = $attribute;
            if ($printable) {
                $details[$attribute] = ['actual' => self::text($attribute, $a), 'expected' => self::text($attribute, $e)];
            }
        };

        $compare('type', strtolower($actual->type), strtolower($expected->type), true);
        $compare('nullable', $actual->nullable, $expected->nullable, true);
        // Only presence: the value itself is never read, whatever it holds.
        $compare('default', $actual->hasDefault, $expected->hasDefault, false);
        $compare('auto_increment', $actual->autoIncrement, $expected->autoIncrement, true);
        $compare('generated', $actual->generated, $expected->generated, true);
        $compare('on_update', $actual->onUpdate, $expected->onUpdate, true);
        $compare('charset', $actual->charset, $expected->charset, true);
        $compare('collation', $actual->collation, $expected->collation, true);

        if ($attributes === []) {
            return null;
        }

        // Report the type as written in the catalog, not lowercased.
        if (isset($details['type'])) {
            $details['type'] = ['actual' => $actual->type, 'expected' => $expected->type];
        }

        return new Difference(Difference::DIFFERENT, 'column', $table, $actual->name, $attributes, $details);
    }

    /** @return list<Difference> */
    private function indexes(TableSchema $actual, TableSchema $expected): array
    {
        $remaining = [];
        foreach ($expected->indexes as $index) {
            $remaining[$index->signature()][] = $index;
        }

        $differences = [];
        foreach ($actual->indexes as $index) {
            if (! empty($remaining[$index->signature()])) {
                array_shift($remaining[$index->signature()]);

                continue;
            }
            $differences[] = $this->indexDifference(Difference::EXTRA, $actual->name, $index);
        }

        foreach ($remaining as $indexes) {
            foreach ($indexes as $index) {
                $differences[] = $this->indexDifference(Difference::MISSING, $actual->name, $index);
            }
        }

        return $differences;
    }

    private function indexDifference(string $kind, string $table, IndexSchema $index): Difference
    {
        return new Difference(
            $kind, 'index', $table, $index->name, [],
            ['columns' => [
                'actual' => $kind === Difference::EXTRA ? implode(', ', $index->columns) : null,
                'expected' => $kind === Difference::MISSING ? implode(', ', $index->columns) : null,
            ]],
            $index->kind(),
        );
    }

    /** @return list<Difference> */
    private function foreignKeys(TableSchema $actual, TableSchema $expected): array
    {
        $remaining = [];
        foreach ($expected->foreignKeys as $fk) {
            $remaining[$fk->signature()][] = $fk;
        }

        $differences = [];
        foreach ($actual->foreignKeys as $fk) {
            $match = empty($remaining[$fk->signature()]) ? null : array_shift($remaining[$fk->signature()]);

            if ($match === null) {
                $differences[] = new Difference(Difference::EXTRA, 'foreign_key', $actual->name, $fk->name, description: self::references($fk));

                continue;
            }

            $attributes = $details = [];
            foreach (['on_delete' => [$fk->onDelete, $match->onDelete], 'on_update' => [$fk->onUpdate, $match->onUpdate]] as $attribute => [$a, $e]) {
                if ($a !== $e) {
                    $attributes[] = $attribute;
                    $details[$attribute] = ['actual' => $a, 'expected' => $e];
                }
            }
            if ($attributes !== []) {
                $differences[] = new Difference(Difference::DIFFERENT, 'foreign_key', $actual->name, $fk->name, $attributes, $details, self::references($fk));
            }
        }

        foreach ($remaining as $fks) {
            foreach ($fks as $fk) {
                $differences[] = new Difference(Difference::MISSING, 'foreign_key', $actual->name, $fk->name, description: self::references($fk));
            }
        }

        return $differences;
    }

    private static function references(ForeignKeySchema $fk): string
    {
        return sprintf('(%s) references %s (%s)', implode(', ', $fk->columns), $fk->parentTable, implode(', ', $fk->parentColumns));
    }

    private static function text(string $attribute, string|bool|null $value): ?string
    {
        return match (true) {
            $attribute === 'nullable' => $value ? 'NULL' : 'NOT NULL',
            is_bool($value) => $value ? 'yes' : 'no',
            default => $value,
        };
    }

    /** @param  list<string>  $ignore */
    public static function ignored(string $table, array $ignore): bool
    {
        foreach ($ignore as $pattern) {
            if (fnmatch(strtolower($pattern), $table)) {
                return true;
            }
        }

        return false;
    }
}
