<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

use Illuminate\Contracts\Config\Repository;
use IsmailElbery\MigrationDataCheck\Analyzer;
use IsmailElbery\MigrationDataCheck\Dialect\Dialects;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;

/**
 * migration:drift: reads the inspected database (--connection) and one built
 * from the migration files (--against), each in its own read-only snapshot,
 * and compares their migration history and catalogs.
 *
 * A different migration history is reported and the comparison still runs:
 * the report says the differences may come from those migrations.
 */
final class DriftAnalyzer
{
    public function __construct(
        private readonly Repository $config,
        private readonly Inspector $inspector,
    ) {}

    /** @param  list<string>  $ignore  table names or shell patterns */
    public function analyze(string $connection, string $against, array $ignore, bool $allowDrift): DriftResult
    {
        $started = hrtime(true);

        if ($connection === $against) {
            return DriftResult::failed($connection, $against, $allowDrift, 'SAME_CONNECTION');
        }

        $drivers = [];
        foreach (['connection' => $connection, 'against' => $against] as $side => $name) {
            $config = $this->config->get("database.connections.{$name}");
            if (! is_array($config) || $config === []) {
                return DriftResult::failed($connection, $against, $allowDrift, 'CONNECTION_NOT_CONFIGURED', $side, 'setup');
            }
            if (Dialects::for($config['driver'] ?? null) === null) {
                return DriftResult::failed($connection, $against, $allowDrift, 'UNSUPPORTED_DRIVER', $side, 'setup');
            }
            $drivers[$side] = $config['driver'];
        }

        if ($drivers['connection'] !== $drivers['against']) {
            return DriftResult::failed($connection, $against, $allowDrift, 'DRIVER_MISMATCH');
        }

        $migrationsTable = Analyzer::migrationsTable($this->config->get('database.migrations'));

        if ($migrationsTable === null) {
            return DriftResult::failed($connection, $against, $allowDrift, 'MIGRATIONS_TABLE_UNKNOWN');
        }

        $actual = $this->inspector->readSchema($connection, $migrationsTable);
        $expected = $this->inspector->readSchema($against, $migrationsTable);

        $errors = [];
        foreach (['connection' => $actual, 'against' => $expected] as $side => $read) {
            foreach ($read->errors as $error) {
                $errors[] = ['side' => $side, 'error' => $error];
            }
        }

        $environment = [
            'driver' => $drivers['connection'],
            'connection' => ['name' => $connection] + $actual->environment,
            'against' => ['name' => $against] + $expected->environment,
        ];
        $elapsed = round((hrtime(true) - $started) / 1e6, 1);

        if ($actual->schema === null || $expected->schema === null) {
            return new DriftResult(DriftResult::ERROR, $allowDrift, $connection, $against, 0, [], [], [], $errors, $environment, $elapsed);
        }

        // The migrations table always differs in content, never in meaning.
        $ignore = [...$ignore, $migrationsTable];
        $differences = (new Comparator)->compare($actual->schema, $expected->schema, $ignore);

        $compared = 0;
        foreach (array_keys($actual->schema->tables) as $key) {
            if (isset($expected->schema->tables[$key]) && ! Comparator::ignored($key, $ignore)) {
                $compared++;
            }
        }

        // Cleanup errors (ROLLBACK, purge) do not make the comparison wrong,
        // but the run still ends in ERROR, as in migration:data-check.
        $status = match (true) {
            $errors !== [] => DriftResult::ERROR,
            $differences !== [] => DriftResult::DRIFT,
            default => DriftResult::PASS,
        };

        return new DriftResult(
            $status, $allowDrift, $connection, $against, $compared, $differences,
            array_values(array_diff($actual->migrations, $expected->migrations)),
            array_values(array_diff($expected->migrations, $actual->migrations)),
            $errors, $environment, $elapsed, $actual->schema,
        );
    }
}
