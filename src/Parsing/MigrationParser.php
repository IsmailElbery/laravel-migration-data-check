<?php

namespace IsmailElbery\MigrationDataCheck\Parsing;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\Operation;
use IsmailElbery\MigrationDataCheck\Rules\Findings;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Reads a migration file as a syntax tree. It never requires the file,
 * instantiates the class or calls up().
 *
 * Supported inside Schema::table('literal', function (Blueprint $x) { ... }):
 *   $x->unique('column');
 *   $x->string('column', <int>)[->nullable()|->default()|->comment()|->charset()|->collation()]->change();
 *
 * Everything else becomes a REVIEW finding with its line. A statement that
 * could change the data the checks read stops all probes for the file.
 */
final class MigrationParser
{
    private const MIGRATION_CLASS = 'Illuminate\Database\Migrations\Migration';

    private const SCHEMA_FACADES = ['Illuminate\Support\Facades\Schema', 'Schema'];

    private const STRING_MODIFIERS = ['nullable', 'default', 'comment', 'charset', 'collation', 'change'];

    private const COLUMN_TYPES = [
        'bigIncrements', 'bigInteger', 'binary', 'boolean', 'char', 'dateTimeTz', 'dateTime', 'date',
        'decimal', 'double', 'enum', 'float', 'foreignId', 'foreignIdFor', 'foreignUlid', 'foreignUuid',
        'geography', 'geometry', 'id', 'increments', 'integer', 'ipAddress', 'json', 'jsonb', 'longText',
        'macAddress', 'mediumIncrements', 'mediumInteger', 'mediumText', 'morphs', 'nullableMorphs',
        'nullableTimestamps', 'nullableUlidMorphs', 'nullableUuidMorphs', 'rememberToken', 'set',
        'smallIncrements', 'smallInteger', 'softDeletes', 'softDeletesTz', 'string', 'text', 'timeTz',
        'time', 'timestampTz', 'timestamp', 'timestamps', 'timestampsTz', 'tinyIncrements', 'tinyInteger',
        'tinyText', 'unsignedBigInteger', 'unsignedInteger', 'unsignedMediumInteger', 'unsignedSmallInteger',
        'unsignedTinyInteger', 'ulid', 'ulidMorphs', 'uuid', 'uuidMorphs', 'vector', 'year',
    ];

    /** Index methods that do not change the column itself. */
    private const INDEX_METHODS = ['index', 'fullText', 'spatialIndex'];

    private const DROP_RENAME_METHODS = [
        'dropColumn', 'renameColumn', 'dropIndex', 'dropUnique', 'dropPrimary', 'dropForeign',
        'dropFullText', 'dropSpatialIndex', 'renameIndex', 'dropTimestamps', 'dropTimestampsTz',
        'dropSoftDeletes', 'dropSoftDeletesTz', 'dropRememberToken', 'dropMorphs', 'dropConstrainedForeignId',
    ];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var list<Operation> */
    private array $operations = [];

    /** @var list<ConnectionDeclaration> */
    private array $connections = [];

    /** @var array<string, int> statements touching table.column */
    private array $touches = [];

    private bool $blocks = false;

    private int $detected = 0;

    private string $file = '';

    public function parse(string $source, string $file): ParsedMigration
    {
        $this->findings = $this->operations = $this->connections = $this->touches = [];
        $this->blocks = false;
        $this->detected = 0;
        $this->file = $file;

        try {
            $nodes = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];
        } catch (PhpParserError) {
            throw new ParseFailure('PARSE_FAILED');
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $nodes = $traverser->traverse($nodes);

        $class = $this->migrationClass($nodes);

        if ($class !== null) {
            $this->analyzeClass($class);
        }

        return $this->result();
    }

    // ---------------------------------------------------------------- file

    /** @param  list<Stmt>  $nodes */
    private function migrationClass(array $nodes): ?Stmt\Class_
    {
        $class = null;

        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Declare_ || $node instanceof Stmt\Use_
                || $node instanceof Stmt\GroupUse || $node instanceof Stmt\Nop) {
                continue;
            }

            if ($class === null
                && $node instanceof Stmt\Return_
                && $node->expr instanceof Expr\New_
                && $node->expr->class instanceof Stmt\Class_
                && $node->expr->class->extends?->toString() === self::MIGRATION_CLASS) {
                $class = $node->expr->class;

                continue;
            }

            return $this->unsupportedFile($node->getStartLine());
        }

        return $class ?? $this->unsupportedFile(null);
    }

    private function unsupportedFile(?int $line): null
    {
        $this->blocks = true;
        $this->findings[] = Findings::unsupportedSyntax('unsupported_file', $line);

        return null;
    }

    private function analyzeClass(Stmt\Class_ $class): void
    {
        $up = null;

        foreach ($class->stmts as $member) {
            if ($member instanceof Stmt\Nop) {
                continue;
            }

            if ($member instanceof Stmt\ClassMethod && in_array($member->name->toString(), ['up', 'down'], true)) {
                if ($member->name->toString() === 'up') {
                    $up = $member;
                }

                // down() is excluded from forward checks.
                continue;
            }

            if ($member instanceof Stmt\Property && count($member->props) === 1
                && $member->props[0]->name->toString() === 'connection' && ! $member->isStatic()) {
                $default = $member->props[0]->default;

                if ($default === null || ($default instanceof Expr\ConstFetch && $default->name->toLowerString() === 'null')) {
                    continue; // no override
                }

                $this->connections[] = new ConnectionDeclaration($this->literalString($default), $member->getStartLine());

                continue;
            }

            if ($member instanceof Stmt\TraitUse) {
                // A trait may define up() or anything else.
                $this->unsupportedFile($member->getStartLine());

                return;
            }

            // e.g. $withinTransaction or shouldRun(): reviewed, does not change data.
            $this->findings[] = Findings::unsupportedSyntax('unsupported_member', $member->getStartLine());
        }

        if ($up === null || ! $up->isPublic() || $up->isStatic() || $up->params !== [] || $up->stmts === null) {
            $this->findings[] = Findings::unsupportedSyntax('no_up_method', $up?->getStartLine());

            return;
        }

        foreach ($up->stmts as $stmt) {
            $this->analyzeUpStatement($stmt);
        }
    }

    // ---------------------------------------------------------------- up()

    private function analyzeUpStatement(Stmt $stmt): void
    {
        if ($stmt instanceof Stmt\Nop) {
            return;
        }

        $line = $stmt->getStartLine();

        if ($stmt instanceof Stmt\If_ || $stmt instanceof Stmt\Foreach_ || $stmt instanceof Stmt\For_
            || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Do_ || $stmt instanceof Stmt\Switch_
            || $stmt instanceof Stmt\TryCatch) {
            $this->detected++;
            $this->block('control_flow', $line);

            return;
        }

        $expr = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
        [$table, $closure, $connection] = $this->schemaTable($expr);

        if ($closure !== null) {
            if ($connection !== false) {
                $this->connections[] = new ConnectionDeclaration($connection, $line);
            }

            if ($table === null) {
                $this->detected++;
                $this->block('dynamic_value', $line);

                return;
            }

            $this->analyzeBlueprintClosure($table, $closure);

            return;
        }

        $this->detected++;

        if ($expr !== null && $this->isSchemaCall($expr)) {
            $method = $this->schemaMethod($expr);

            if ($method === 'create') {
                // A new table holds no existing rows.
                $this->findings[] = Findings::unsupportedSyntax('schema_operation', $line);
            } else {
                $this->block('schema_operation', $line);
            }

            return;
        }

        $this->block('raw_statement', $line);
    }

    /**
     * Matches Schema::table('t', closure) and Schema::connection('c')->table('t', closure).
     *
     * @return array{0: ?string, 1: Expr\Closure|Expr\ArrowFunction|null, 2: string|null|false}
     *                                                                                          table (null if dynamic), closure, connection (false = none, null = computed)
     */
    private function schemaTable(?Expr $expr): array
    {
        $connection = false;

        if ($expr instanceof Expr\MethodCall && $this->methodName($expr) === 'table'
            && $expr->var instanceof Expr\StaticCall && $this->isSchemaFacade($expr->var->class)
            && $this->methodName($expr->var) === 'connection') {
            $connectionArgs = $this->args($expr->var);
            $connection = $connectionArgs !== null && count($connectionArgs) === 1 ? $this->literalString($connectionArgs[0]) : null;
            $call = $expr;
        } elseif ($expr instanceof Expr\StaticCall && $this->isSchemaFacade($expr->class) && $this->methodName($expr) === 'table') {
            $call = $expr;
        } else {
            return [null, null, false];
        }

        $args = $this->args($call);

        if ($args === null || count($args) !== 2
            || ! ($args[1] instanceof Expr\Closure || $args[1] instanceof Expr\ArrowFunction)) {
            return [null, null, false];
        }

        return [$this->literalString($args[0]), $args[1], $connection];
    }

    private function isSchemaCall(Expr $expr): bool
    {
        while ($expr instanceof Expr\MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\StaticCall && $this->isSchemaFacade($expr->class);
    }

    private function schemaMethod(Expr $expr): ?string
    {
        while ($expr instanceof Expr\MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\StaticCall ? $this->methodName($expr) : null;
    }

    private function isSchemaFacade(Node $class): bool
    {
        return $class instanceof Name && in_array($class->toString(), self::SCHEMA_FACADES, true);
    }

    // ---------------------------------------------------------------- Blueprint closure

    private function analyzeBlueprintClosure(string $table, Expr\Closure|Expr\ArrowFunction $closure): void
    {
        $line = $closure->getStartLine();

        if (count($closure->params) !== 1 || ! is_string($closure->params[0]->var->name)
            || ($closure instanceof Expr\Closure && $closure->uses !== [])) {
            $this->detected++;
            $this->block('dynamic_value', $line);

            return;
        }

        $param = $closure->params[0]->var->name;

        if ($closure instanceof Expr\ArrowFunction) {
            $this->detected++;
            $this->analyzeBlueprintStatement($table, $param, $closure->expr, $closure->expr->getStartLine());

            return;
        }

        foreach ($closure->stmts as $stmt) {
            if ($stmt instanceof Stmt\Nop) {
                continue;
            }

            $this->detected++;

            if (! $stmt instanceof Stmt\Expression) {
                $this->block($this->isControlFlow($stmt) ? 'control_flow' : 'raw_statement', $stmt->getStartLine());

                continue;
            }

            $this->analyzeBlueprintStatement($table, $param, $stmt->expr, $stmt->getStartLine());
        }
    }

    private function analyzeBlueprintStatement(string $table, string $param, Expr $expr, int $line): void
    {
        // Collect the chain $param->a(...)->b(...)->c(...) in source order.
        $calls = [];
        $node = $expr;

        while ($node instanceof Expr\MethodCall) {
            if ($this->methodName($node) === null || $this->args($node) === null) {
                $this->block('dynamic_value', $line);

                return;
            }
            $calls[] = $node;
            $node = $node->var;
        }

        if ($calls === [] || ! $node instanceof Expr\Variable || $node->name !== $param) {
            $this->block('unknown_receiver', $line);

            return;
        }

        $calls = array_reverse($calls);
        $first = $this->methodName($calls[0]);
        $names = array_map(fn ($c) => $this->methodName($c), $calls);

        match (true) {
            $first === 'unique' => $this->unique($table, $calls, $line),
            $first === 'string' && in_array('change', $names, true) => $this->stringChange($table, $calls, $line),
            in_array($first, self::COLUMN_TYPES, true) => $this->columnDefinition($table, $calls, $names, $line),
            $first === 'primary' => $this->columnLocalReview('index', $table, $calls[0], $line, touches: true),
            $first === 'foreign' => $this->columnLocalReview('foreign_key', $table, $calls[0], $line, touches: false),
            in_array($first, self::INDEX_METHODS, true) => $this->columnLocalReview('index', $table, $calls[0], $line, touches: false),
            in_array($first, self::DROP_RENAME_METHODS, true) => $this->columnLocalReview('drop_or_rename', $table, $calls[0], $line, touches: true),
            default => $this->block('unknown_method', $line),
        };
    }

    /** @param  list<Expr\MethodCall>  $calls */
    private function unique(string $table, array $calls, int $line): void
    {
        $args = $this->args($calls[0]);
        $column = count($calls) === 1 && count($args) === 1 ? $this->singleColumn($args[0]) : null;

        if ($column !== null) {
            $this->operations[] = new Operation(Operation::UNIQUE, $table, $column, $this->file, $line, null, true, []);
            $this->touch($table, $column);

            return;
        }

        $this->columnLocalReview('unique_with_options', $table, $calls[0], $line, touches: false);
    }

    /** @param  list<Expr\MethodCall>  $calls */
    private function stringChange(string $table, array $calls, int $line): void
    {
        $args = $this->args($calls[0]);
        $column = isset($args[0]) ? $this->literalString($args[0]) : null;

        if ($column === null) {
            $this->block('dynamic_value', $line);

            return;
        }

        $this->touch($table, $column);

        if (count($args) !== 2 || ! $args[1] instanceof Scalar\Int_) {
            $this->findings[] = Findings::unsupportedSyntax('string_without_length', $line, $table, $column);

            return;
        }

        $modifiers = [];
        $nullable = false;

        foreach (array_slice($calls, 1) as $call) {
            $name = $this->methodName($call);
            $callArgs = $this->args($call);

            if (! in_array($name, self::STRING_MODIFIERS, true) || array_key_exists($name, $modifiers)) {
                $this->findings[] = Findings::unsupportedSyntax('unsupported_modifier', $line, $table, $column);

                return;
            }

            switch ($name) {
                case 'change':
                    $value = null;
                    break;
                case 'nullable':
                    $value = $callArgs === [] ? true : (count($callArgs) === 1 ? $this->literalBool($callArgs[0]) : null);
                    if ($value === null) {
                        $this->findings[] = Findings::unsupportedSyntax('dynamic_value', $line, $table, $column);

                        return;
                    }
                    $nullable = $value;
                    break;
                case 'charset':
                case 'collation':
                    $value = count($callArgs) === 1 ? $this->literalString($callArgs[0]) : null;
                    if ($value === null) {
                        // Guide: a computed charset or collation skips probes for the file.
                        $this->block('computed_charset', $line, $table, $column);

                        return;
                    }
                    break;
                default: // default(), comment(): presence is what matters
                    $value = count($callArgs) === 1 ? $this->literalScalar($callArgs[0]) : null;
            }

            $modifiers[$name] = $value;
        }

        unset($modifiers['change']);

        $this->operations[] = new Operation(
            Operation::STRING_CHANGE, $table, $column, $this->file, $line,
            $args[1]->value, $nullable, $modifiers,
        );
    }

    /**
     * @param  list<Expr\MethodCall>  $calls
     * @param  list<string|null>  $names
     */
    private function columnDefinition(string $table, array $calls, array $names, int $line): void
    {
        $first = $names[0];
        $args = $this->args($calls[0]);
        $column = isset($args[0]) ? $this->literalString($args[0]) : null;

        if (isset($args[0]) && $column === null && $first !== 'foreignIdFor') {
            $this->block('dynamic_value', $line);

            return;
        }

        if (in_array('change', $names, true)) {
            $this->findings[] = Findings::unsupportedSyntax('unsupported_change', $line, $table, $column);
            if ($column !== null) {
                $this->touch($table, $column);
            }

            return;
        }

        $reason = in_array($first, ['foreignId', 'foreignIdFor', 'foreignUuid', 'foreignUlid'], true)
            && in_array('constrained', $names, true) ? 'convention_foreign_key' : 'new_column';

        $this->findings[] = Findings::unsupportedSyntax($reason, $line, $table, $column);
        if ($column !== null) {
            $this->touch($table, $column);
        }
    }

    private function columnLocalReview(string $reason, string $table, Expr\MethodCall $call, int $line, bool $touches): void
    {
        $columns = [];

        foreach ($this->args($call) as $arg) {
            $names = $this->literalStrings($arg);

            if ($names === null) {
                $this->block('dynamic_value', $line, $table);

                return;
            }
            array_push($columns, ...$names);
        }

        $this->findings[] = Findings::unsupportedSyntax($reason, $line, $table, $columns[0] ?? null);

        if ($touches) {
            foreach ($columns as $column) {
                $this->touch($table, $column);
            }
        }
    }

    // ---------------------------------------------------------------- result

    private function block(string $reason, ?int $line, ?string $table = null, ?string $column = null): void
    {
        $this->blocks = true;
        $this->findings[] = Findings::unsupportedSyntax($reason, $line, $table, $column);
    }

    private function touch(string $table, string $column): void
    {
        $key = $table.'.'.strtolower($column);
        $this->touches[$key] = ($this->touches[$key] ?? 0) + 1;
    }

    private function result(): ParsedMigration
    {
        $operations = [];
        $deferred = 0;

        foreach ($this->operations as $op) {
            if ($this->touches[$op->table.'.'.strtolower($op->column)] > 1) {
                $deferred++;
                $this->findings[] = Findings::unsupportedSyntax('same_column_modified_twice', $op->line, $op->table, $op->column);

                continue;
            }
            $operations[] = $op;
        }

        usort($this->findings, fn (Finding $a, Finding $b) => ($a->line ?? 0) <=> ($b->line ?? 0));
        usort($this->connections, fn (ConnectionDeclaration $a, ConnectionDeclaration $b) => $a->line <=> $b->line);

        return new ParsedMigration(
            $operations, $this->findings, $this->connections, $this->blocks,
            $this->detected, count($this->operations), $deferred,
        );
    }

    // ---------------------------------------------------------------- literals

    private function methodName(Expr\MethodCall|Expr\StaticCall $call): ?string
    {
        return $call->name instanceof Identifier ? $call->name->toString() : null;
    }

    /**
     * Positional arguments only; null for named, unpacked or first-class-callable syntax.
     *
     * @return list<Expr>|null
     */
    private function args(Expr\MethodCall|Expr\StaticCall $call): ?array
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $args = [];
        foreach ($call->args as $arg) {
            if (! $arg instanceof Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
                return null;
            }
            $args[] = $arg->value;
        }

        return $args;
    }

    private function literalString(Node $node): ?string
    {
        return $node instanceof Scalar\String_ ? $node->value : null;
    }

    /** A string, or an array holding exactly one string. */
    private function singleColumn(Node $node): ?string
    {
        $names = $this->literalStrings($node);

        return $names !== null && count($names) === 1 ? $names[0] : null;
    }

    /** @return list<string>|null */
    private function literalStrings(Node $node): ?array
    {
        if ($node instanceof Scalar\String_) {
            return [$node->value];
        }

        if (! $node instanceof Expr\Array_) {
            return null;
        }

        $names = [];
        foreach ($node->items as $item) {
            if ($item === null || $item->key !== null || $item->unpack || ! $item->value instanceof Scalar\String_) {
                return null;
            }
            $names[] = $item->value->value;
        }

        return $names;
    }

    private function literalBool(Node $node): ?bool
    {
        if ($node instanceof Expr\ConstFetch) {
            return match ($node->name->toLowerString()) {
                'true' => true,
                'false' => false,
                default => null,
            };
        }

        return null;
    }

    private function literalScalar(Node $node): string|int|float|bool|null
    {
        return match (true) {
            $node instanceof Scalar\String_, $node instanceof Scalar\Int_, $node instanceof Scalar\Float_ => $node->value,
            default => $this->literalBool($node),
        };
    }

    private function isControlFlow(Stmt $stmt): bool
    {
        return $stmt instanceof Stmt\If_ || $stmt instanceof Stmt\Foreach_ || $stmt instanceof Stmt\For_
            || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Do_ || $stmt instanceof Stmt\Switch_
            || $stmt instanceof Stmt\TryCatch;
    }
}
