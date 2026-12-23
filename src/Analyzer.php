<?php

namespace IsmailElbery\MigrationDataCheck;

use Illuminate\Contracts\Config\Repository as Config;
use IsmailElbery\MigrationDataCheck\Data\Coverage;
use IsmailElbery\MigrationDataCheck\Data\ExecutionSummary;
use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\Severity;
use IsmailElbery\MigrationDataCheck\Data\Status;
use IsmailElbery\MigrationDataCheck\Data\StrictMode;
use IsmailElbery\MigrationDataCheck\Environment\ConnectionPolicy;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;
use IsmailElbery\MigrationDataCheck\Dialect\Dialect;
use IsmailElbery\MigrationDataCheck\Dialect\Dialects;
use IsmailElbery\MigrationDataCheck\Inspection\Identifier;
use IsmailElbery\MigrationDataCheck\Inspection\MetadataReader;
use IsmailElbery\MigrationDataCheck\Inspection\Outcome;
use IsmailElbery\MigrationDataCheck\Parsing\MigrationParser;
use IsmailElbery\MigrationDataCheck\Parsing\ParsedMigration;
use IsmailElbery\MigrationDataCheck\Parsing\ParseFailure;
use IsmailElbery\MigrationDataCheck\Rules\Findings;
use IsmailElbery\MigrationDataCheck\Rules\Planner;

/**
 * Parse, apply the connection policy, inspect, then aggregate one result.
 * This is the only place that decides status and coverage.
 */
final class Analyzer
{
    public function __construct(
        private readonly Config $config,
        private readonly Inspector $inspector,
        private readonly MigrationParser $parser = new MigrationParser,
        private readonly Planner $planner = new Planner,
        private readonly ConnectionPolicy $policy = new ConnectionPolicy,
    ) {}

    /**
     * @param  string  $path  absolute, already validated path of the migration
     * @param  string  $file  path shown in reports
     */
    public function analyze(string $path, string $file, string $inspection, string $target, bool $allowReview): InspectionResult
    {
        $started = hrtime(true);
        $migration = basename($path, '.php');

        try {
            $parsed = $this->parser->parse((string) file_get_contents($path), $file);
        } catch (ParseFailure) {
            return self::failed($file, $allowReview, new InspectionError('parse', 'PARSE_FAILED'), $started);
        }

        $context = $this->target($target, $inspection);

        if ($context instanceof InspectionError) {
            return self::failed($file, $allowReview, $context, $started);
        }

        $findings = array_merge($parsed->findings, $context->findings);
        $mode = $context->mode;
        $migrationsTable = $context->migrationsTable;
        $environment = $context->environment;

        // Whole-file decisions: no probe runs at all.
        $rejection = $this->policy->decide($parsed->connections, $target);
        $rejected = $rejection !== null;

        if ($rejection !== null) {
            $findings[] = $rejection;
        } elseif ($context->prefixed) {
            $findings[] = Findings::fileUnsupportedSchema('table_prefix');
            $rejected = true;
        }

        if ($rejected || $parsed->blocksProbes || $parsed->operations === []) {
            if ($parsed->operations === [] && $parsed->findings === [] && ! $rejected) {
                $findings[] = Findings::unsupportedSyntax('nothing_to_check', null);
            }

            $outcome = new Outcome([], [], 0, 0, count($parsed->operations), 0, true, false, []);
        } else {
            $outcome = $this->inspector->inspect(
                $inspection,
                $migrationsTable,
                $migration,
                fn (MetadataReader $reader, Dialect $dialect) => $this->planner->plan($parsed->operations, $reader, $dialect, $mode, $parsed->createdTables),
            );

            if ($outcome->alreadyApplied) {
                $findings[] = Findings::alreadyApplied();
            }
        }

        return $this->aggregate($file, $allowReview, $parsed, $findings, $outcome, $environment, $started);
    }

    /**
     * Checks the migration connection's configuration and estimates its SQL
     * mode. Shared by single-file and pending runs.
     */
    public function target(string $target, string $inspection): TargetContext|InspectionError
    {
        $targetConfig = $this->config->get("database.connections.{$target}");

        if (! is_array($targetConfig)) {
            return new InspectionError('input', 'TARGET_NOT_CONFIGURED');
        }

        $dialect = Dialects::for($targetConfig['driver'] ?? null);

        if ($dialect === null) {
            return new InspectionError('input', 'TARGET_UNSUPPORTED_DRIVER');
        }

        // Checked here only when both exist; the Inspector reports a missing
        // or unsupported inspection connection itself.
        $inspectionConfig = $this->config->get("database.connections.{$inspection}");
        $inspectionDriver = is_array($inspectionConfig) ? ($inspectionConfig['driver'] ?? null) : null;

        if (Dialects::for($inspectionDriver) !== null && $inspectionDriver !== $dialect->driver()) {
            return new InspectionError('input', 'DRIVER_MISMATCH');
        }

        $migrationsTable = self::migrationsTable($this->config->get('database.migrations'));

        if ($migrationsTable === null) {
            return new InspectionError('input', 'MIGRATIONS_TABLE_UNKNOWN');
        }

        [$mode, $modeEnvironment] = $dialect->migrationMode($targetConfig);

        return new TargetContext(
            $mode,
            $migrationsTable,
            ['driver' => $dialect->driver(), 'migration_connection' => $target] + $modeEnvironment,
            $mode === StrictMode::Enabled ? [] : [Findings::nonStrict($mode)],
            ($targetConfig['prefix'] ?? '') !== '',
        );
    }

    /**
     * The one place that decides a file's status and coverage.
     *
     * @param  list<Finding>  $findings
     * @param  array<string, string|int|null>  $environment
     */
    public function aggregate(
        string $file, bool $allowReview, ParsedMigration $parsed, array $findings,
        Outcome $outcome, array $environment, int $started,
    ): InspectionResult {
        $findings = array_merge($findings, $outcome->findings);
        usort($findings, fn (Finding $a, Finding $b) => ($a->line ?? 0) <=> ($b->line ?? 0));

        $skipped = $parsed->deferred + ($outcome->alreadyApplied ? count($parsed->operations) : $outcome->skipped);

        $coverage = match (true) {
            $outcome->completed === 0 => Coverage::None,
            $skipped > 0, $outcome->completed < $outcome->planned, ! $outcome->reliable => Coverage::Partial,
            default => Coverage::Complete,
        };

        $severities = array_map(fn (Finding $f) => $f->severity, $findings);

        // Explicit precedence, not the highest number: CONFLICT > ERROR > REVIEW > PASS.
        $status = match (true) {
            in_array(Severity::Conflict, $severities, true) => Status::Conflict,
            $outcome->errors !== [] => Status::Error,
            in_array(Severity::Review, $severities, true), $coverage !== Coverage::Complete => Status::Review,
            default => Status::Pass,
        };

        return new InspectionResult(
            $file, $status, $allowReview, $coverage,
            new ExecutionSummary(
                $parsed->detected, $parsed->supported, $skipped,
                $outcome->planned, $outcome->completed, $outcome->queries,
                round((hrtime(true) - $started) / 1e6, 1),
            ),
            $findings, $outcome->errors,
            $environment + $outcome->environment + ['replica_lag_seconds' => null, 'replica_lag_source' => 'unknown'],
        );
    }

    public static function failed(string $file, bool $allowReview, InspectionError $error, ?int $started = null): InspectionResult
    {
        return new InspectionResult(
            $file, Status::Error, $allowReview, Coverage::None,
            new ExecutionSummary(0, 0, 0, 0, 0, 0, $started === null ? 0.0 : round((hrtime(true) - $started) / 1e6, 1)),
            [], [$error], [],
        );
    }

    /** config('database.migrations') may be a string or an array with a "table" key. */
    public static function migrationsTable(mixed $config): ?string
    {
        $table = is_array($config) ? ($config['table'] ?? null) : $config;

        return is_string($table) && Identifier::valid($table) ? $table : null;
    }
}
