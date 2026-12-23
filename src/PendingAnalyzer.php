<?php

namespace IsmailElbery\MigrationDataCheck;

use Illuminate\Database\Connection;
use IsmailElbery\MigrationDataCheck\Data\AddColumn;
use IsmailElbery\MigrationDataCheck\Data\Coverage;
use IsmailElbery\MigrationDataCheck\Data\CreateTable;
use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\ForeignKey;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\Operation;
use IsmailElbery\MigrationDataCheck\Data\RenameColumn;
use IsmailElbery\MigrationDataCheck\Data\PendingResult;
use IsmailElbery\MigrationDataCheck\Data\Severity;
use IsmailElbery\MigrationDataCheck\Data\Status;
use IsmailElbery\MigrationDataCheck\Data\UniqueIndex;
use IsmailElbery\MigrationDataCheck\Dialect\Dialect;
use IsmailElbery\MigrationDataCheck\Environment\ConnectionPolicy;
use IsmailElbery\MigrationDataCheck\Inspection\Check;
use IsmailElbery\MigrationDataCheck\Inspection\InspectionFailure;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use IsmailElbery\MigrationDataCheck\Inspection\Outcome;
use IsmailElbery\MigrationDataCheck\Inspection\Plan;
use IsmailElbery\MigrationDataCheck\Parsing\MigrationParser;
use IsmailElbery\MigrationDataCheck\Parsing\ParsedMigration;
use IsmailElbery\MigrationDataCheck\Parsing\ParseFailure;
use IsmailElbery\MigrationDataCheck\Rules\Findings;
use IsmailElbery\MigrationDataCheck\Rules\Planner;

/**
 * Checks every pending migration in the order migrate runs them, in one
 * read-only snapshot. Each file is checked against the database as the
 * earlier pending files will have left it, as far as that is known:
 *
 *   - a table an earlier file creates is empty
 *   - a column an earlier file changes is not checked again (REVIEW)
 *   - after a statement that was not analyzed, data may have changed:
 *     later CONFLICTs become REVIEW
 */
final class PendingAnalyzer
{
    public function __construct(
        private readonly Analyzer $analyzer,
        private readonly Inspector $inspector,
        private readonly MigrationParser $parser = new MigrationParser,
        private readonly Planner $planner = new Planner,
        private readonly ConnectionPolicy $policy = new ConnectionPolicy,
    ) {}

    /**
     * @param  array<string, array{0: string, 1: string}>  $files  migration name => [absolute path, path shown in reports], in run order
     * @param  string|null  $schemaDump  the schema dump migrate would load when no migration has run, if it exists
     */
    public function analyze(array $files, string $inspection, string $target, bool $allowReview, ?string $schemaDump = null): PendingResult
    {
        $started = hrtime(true);
        $context = $this->analyzer->target($target, $inspection);

        if ($context instanceof InspectionError) {
            return $this->result($allowReview, [], [], [$context], 0, $started, []);
        }

        if ($context->prefixed) {
            return $this->result($allowReview, [], [...$context->findings, Findings::fileUnsupportedSchema('table_prefix')], [], 0, $started, $context->environment);
        }

        /** @var array<string, array<string, mixed>> $state per pending file, by path shown in reports */
        $state = [];

        $outcome = $this->inspector->inspect(
            $inspection,
            $context->migrationsTable,
            null,
            function (MetadataReader $reader, Dialect $dialect) use ($files, $context, $target, $schemaDump, &$state): Plan {
                $ran = array_flip($reader->ranMigrations($context->migrationsTable));

                if ($ran === [] && $schemaDump !== null) {
                    throw new InspectionFailure('SCHEMA_DUMP_NOT_SUPPORTED');
                }

                $pending = array_diff_key($files, $ran);

                return $this->plan($pending, $reader, $dialect, $context, $target, $state);
            },
        );

        $results = [];
        $global = [];

        foreach ($outcome->errors as $error) {
            if ($error->file === null) {
                $global[] = $error;
            }
        }

        foreach ($state as $display => $file) {
            $results[] = $this->fileResult($display, $file, $outcome, $allowReview, $context->environment, $started);
        }

        return $this->result($allowReview, $results, $context->findings, $global, $outcome->queries, $started, $context->environment + $outcome->environment);
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $pending
     * @param  array<string, array<string, mixed>>  $state
     */
    private function plan(array $pending, MetadataReader $reader, Dialect $dialect, TargetContext $context, string $target, array &$state): Plan
    {
        $checks = $tables = [];
        $touched = $created = [];
        $renames = []; // table => lowercase name in the migrations => name in the database, or null when gone
        $unanalyzed = null; // the first earlier file whose statements were not all analyzed

        foreach ($pending as [$path, $display]) {
            try {
                $parsed = $this->parser->parse((string) file_get_contents($path), $display);
            } catch (ParseFailure) {
                $state[$display] = ['failed' => 'PARSE_FAILED'];
                $unanalyzed ??= $display;

                continue;
            }

            $findings = $parsed->findings;
            $file = ['parsed' => $parsed, 'findings' => [], 'probe' => [], 'planned' => 0, 'completed' => 0, 'skipped' => 0, 'after' => $unanalyzed];

            $rejection = $this->policy->decide($parsed->connections, $target);

            if ($rejection !== null) {
                // The file runs on another database: it neither reads nor changes this one.
                $findings[] = $rejection;
                $file['findings'] = $findings;
                $file['skipped'] = count($parsed->operations);
                $state[$display] = $file;

                continue;
            }

            $operations = [];
            foreach ($parsed->operations as $op) {
                if (array_intersect($this->keys($op), $touched) !== []) {
                    $findings[] = Findings::unsupportedSyntax('changed_by_earlier_migration', $op->line, $op->table, $op->column);
                    $file['skipped']++;

                    continue;
                }
                $operations[] = $op;
            }

            if ($parsed->blocksProbes || $operations === []) {
                if ($parsed->operations === [] && $parsed->findings === []) {
                    $findings[] = Findings::unsupportedSyntax('nothing_to_check', null);
                }
                $file['skipped'] += $parsed->blocksProbes ? count($operations) : 0;
            } else {
                // Tables created earlier, or earlier in this file, are empty.
                $plan = $this->planner->plan($operations, $reader, $dialect, $context->mode, array_merge($created, $parsed->createdTables), $renames);
                array_push($findings, ...$plan->findings);
                array_push($tables, ...$plan->tables);
                $file['planned'] = count($plan->checks);
                $file['skipped'] += $plan->skipped;

                foreach ($plan->checks as $check) {
                    $checks[] = $this->attributed($check, $display, $state);
                }
            }

            $file['findings'] = $findings;
            $state[$display] = $file;

            array_push($touched, ...$parsed->touched);
            array_push($created, ...$parsed->createdTables);

            // Later files use the new names. A rename runs whether or not the
            // file was analyzed; one deferred by the parser is not in operations,
            // and its column is in touched, so later checks on it are skipped.
            foreach ($parsed->operations as $op) {
                if ($op instanceof RenameColumn) {
                    $from = $op->table.'.'.strtolower($op->column);
                    $map = $renames[$op->table] ?? [];
                    $physical = array_key_exists(strtolower($op->column), $map) ? $map[strtolower($op->column)] : $op->column;
                    $map[strtolower($op->to)] = $physical;
                    $map[strtolower($op->column)] = null;
                    $renames[$op->table] = $map;

                    if (in_array($from, $touched, true)) {
                        $touched[] = $op->table.'.'.strtolower($op->to);
                    }
                }
            }

            if ($parsed->blocksProbes) {
                $unanalyzed ??= $display;
            }
        }

        return new Plan($checks, [], array_values(array_unique($tables)), 0);
    }

    /**
     * Runs the check as part of its file: findings and completion are
     * recorded for that file, and an error names it.
     *
     * @param  array<string, array<string, mixed>>  $state
     */
    private function attributed(Check $check, string $display, array &$state): Check
    {
        return new Check($check->rule, $check->line, function (Connection $db) use ($check, $display, &$state) {
            array_push($state[$display]['probe'], ...$check->run($db));
            $state[$display]['completed']++;

            return [];
        }, $display);
    }

    /** @return list<string> "table.column" keys an operation reads */
    private function keys(Operation $op): array
    {
        // A rename depends on no column definition; a create on no existing column.
        if ($op instanceof CreateTable || $op instanceof RenameColumn) {
            return [];
        }

        $columns = $op instanceof UniqueIndex || $op instanceof ForeignKey ? $op->columns : [$op->column];
        $keys = array_map(fn (string $c) => $op->table.'.'.strtolower($c), $columns);

        if ($op instanceof ForeignKey) {
            foreach ($op->parentColumns as $c) {
                $keys[] = $op->parentTable.'.'.strtolower($c);
            }
        }

        if ($op instanceof AddColumn && $op->references !== null) {
            $keys[] = $op->references[0].'.'.strtolower($op->references[1]);
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $file
     * @param  array<string, string|int|null>  $environment
     */
    private function fileResult(string $display, array $file, Outcome $outcome, bool $allowReview, array $environment, int $started): InspectionResult
    {
        if (isset($file['failed'])) {
            return Analyzer::failed($display, $allowReview, new InspectionError('parse', $file['failed'], file: $display));
        }

        /** @var ParsedMigration $parsed */
        $parsed = $file['parsed'];
        $findings = array_merge($file['findings'], $file['probe']);

        if ($file['after'] !== null) {
            $findings = array_map(fn (Finding $f) => $this->downgrade($f, $file['after']), $findings);
        }

        $errors = array_values(array_filter($outcome->errors, fn (InspectionError $e) => $e->file === $display));

        $own = new Outcome([], $errors, $file['planned'], $file['completed'], $file['skipped'], 0, $outcome->reliable, false, []);

        return $this->analyzer->aggregate($display, $allowReview, $parsed, $findings, $own, $environment + $outcome->environment, $started);
    }

    /** A conflict that an earlier, unanalyzed statement may resolve is no longer certain. */
    private function downgrade(Finding $finding, string $earlier): Finding
    {
        if ($finding->severity !== Severity::Conflict) {
            return $finding;
        }

        return new Finding(
            $finding->code, Severity::Review,
            $finding->message.sprintf(' in the current data; not certain, because %s runs first and has statements that were not analyzed', $earlier),
            $finding->remediation, $finding->table, $finding->column, $finding->line, $finding->attributes,
            'earlier_unanalyzed_migration',
        );
    }

    /**
     * @param  list<InspectionResult>  $files
     * @param  list<Finding>  $findings
     * @param  list<InspectionError>  $errors
     * @param  array<string, string|int|null>  $environment
     */
    private function result(bool $allowReview, array $files, array $findings, array $errors, int $queries, int $started, array $environment): PendingResult
    {
        $statuses = array_map(fn (InspectionResult $f) => $f->status, $files);
        $severities = array_map(fn (Finding $f) => $f->severity, $findings);

        // The same precedence as for one file: CONFLICT > ERROR > REVIEW > PASS.
        $status = match (true) {
            in_array(Status::Conflict, $statuses, true) => Status::Conflict,
            $errors !== [] || in_array(Status::Error, $statuses, true) => Status::Error,
            in_array(Status::Review, $statuses, true), in_array(Severity::Review, $severities, true) => Status::Review,
            default => Status::Pass,
        };

        $coverages = array_unique(array_map(fn (InspectionResult $f) => $f->coverage->value, $files));
        $coverage = match (true) {
            $errors !== [] && $files === [] => Coverage::None,
            $coverages === [] => $errors === [] ? Coverage::Complete : Coverage::Partial,
            count($coverages) === 1 => Coverage::from(reset($coverages)),
            default => Coverage::Partial,
        };

        if ($status === Status::Pass && $coverage !== Coverage::Complete) {
            $status = Status::Review;
        }

        return new PendingResult(
            $status, $allowReview, $coverage, $files, $findings, $errors, $queries,
            round((hrtime(true) - $started) / 1e6, 1),
            $environment + ['replica_lag_seconds' => null, 'replica_lag_source' => 'unknown'],
        );
    }
}
