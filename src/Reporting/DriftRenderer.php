<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

use IsmailElbery\MigrationDataCheck\Drift\Difference;
use IsmailElbery\MigrationDataCheck\Drift\DriftResult;

/**
 * migration:drift reports. Only catalog facts are printed: names, types,
 * collations, nullability, index columns, foreign key actions. Never a
 * default value, a comment or a row.
 */
final class DriftRenderer
{
    /** Environment keys allowed per connection. */
    private const CONNECTION_KEYS = ['name', 'mysql_version', 'postgres_version', 'snapshot', 'replica_lag_seconds', 'replica_lag_source'];

    private const GENERATOR = 'https://github.com/kitloong/laravel-migrations-generator';

    public function text(DriftResult $result): string
    {
        $out = [];
        $out[] = sprintf('Schema drift: %s vs. %s (migrations)', $result->connection, $result->against);
        $out[] = sprintf(
            'Status: %s (exit %d) · %d tables compared · %d difference%s · %s ms',
            $result->status, $result->exitCode(), $result->tablesCompared,
            count($result->differences), count($result->differences) === 1 ? '' : 's', $result->elapsedMs,
        );

        if ($result->differences !== []) {
            $out[] = '';
            foreach ($result->differences as $difference) {
                [$subject, $detail] = $this->describe($difference);
                $out[] = rtrim(sprintf('  %-9s  %-11s  %s  %s', strtoupper($difference->kind), self::object($difference->object), $subject, $detail));
            }
        }

        if ($result->historyDiffers()) {
            $out[] = '';
            $out[] = 'Migration history differs: the differences above may come from these migrations.';
            foreach ([[$result->connection, $result->onlyHere], [$result->against, $result->onlyInReference]] as [$name, $migrations]) {
                if ($migrations !== []) {
                    $out[] = sprintf('  Recorded only in %s:', $name);
                    foreach ($migrations as $migration) {
                        $out[] = '    '.$migration;
                    }
                }
            }
        }

        if ($result->errors !== []) {
            $out[] = '';
            $out[] = 'Errors:';
            foreach ($result->errors as ['side' => $side, 'error' => $error]) {
                $where = $side === null ? '' : ' '.($side === 'connection' ? $result->connection : $result->against);
                $out[] = sprintf('  [%s%s] %s: %s', $error->phase, $where, $error->code, ErrorMessages::for($error->code));
            }
        }

        if ($result->generated !== null) {
            $out[] = '';
            $out[] = $this->generatedLine($result->generated);
        }

        if ($this->hasExtraTables($result) && $result->generated === null) {
            $out[] = '';
            $out[] = 'To write migrations for extra tables, see '.self::GENERATOR;
        }

        if ($result->status === DriftResult::PASS) {
            $out[] = '';
            $out[] = 'PASS compares tables, columns, indexes and foreign keys. Views, triggers, routines, check constraints,';
            $out[] = 'partitions, comments and column order are not compared.';
        }

        return implode("\n", $out)."\n";
    }

    /** @return array<string, mixed> */
    public function toArray(DriftResult $result): array
    {
        return [
            'schema_version' => JsonRenderer::SCHEMA_VERSION,
            'command' => 'drift',
            'status' => $result->status,
            'exit_code' => $result->exitCode(),
            'connection' => $result->connection,
            'against' => $result->against,
            'tables_compared' => $result->tablesCompared,
            'errors' => array_map(fn (array $e) => [
                'side' => $e['side'],
                'phase' => $e['error']->phase,
                'code' => $e['error']->code,
                'message' => ErrorMessages::for($e['error']->code),
            ], $result->errors),
            'differences' => array_map(fn (Difference $d) => array_filter([
                'kind' => $d->kind,
                'object' => $d->object,
                'table' => $d->table,
                'name' => $d->name,
                'attributes' => $d->attributes,
                'details' => $d->details,
                'description' => $d->description,
            ], fn ($value) => $value !== null && $value !== []), $result->differences),
            'migrations' => [
                'only_here' => $result->onlyHere,
                'only_in_reference' => $result->onlyInReference,
            ],
            'generated' => $result->generated,
            'summary' => [
                'differences' => count($result->differences),
                'extra' => $this->count($result, Difference::EXTRA),
                'missing' => $this->count($result, Difference::MISSING),
                'different' => $this->count($result, Difference::DIFFERENT),
                'errors' => count($result->errors),
                'elapsed_ms' => $result->elapsedMs,
            ],
            'environment' => $this->environment($result->environment),
        ];
    }

    public function json(DriftResult $result): string
    {
        return json_encode($this->toArray($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }

    /** One ::warning per difference, without a file: drift lives in the database. */
    public function github(DriftResult $result): string
    {
        $lines = [];

        foreach ($result->differences as $difference) {
            [$subject, $detail] = $this->describe($difference);
            $lines[] = sprintf(
                '::warning title=%s::%s',
                GithubRenderer::property('Schema drift: '.$difference->kind.' '.self::object($difference->object)),
                GithubRenderer::data(trim($subject.' '.$detail)),
            );
        }

        if ($result->historyDiffers()) {
            $lines[] = sprintf(
                '::warning title=%s::%s',
                GithubRenderer::property('Schema drift: migration history differs'),
                GithubRenderer::data(sprintf('%d recorded only in %s, %d only in %s',
                    count($result->onlyHere), $result->connection, count($result->onlyInReference), $result->against)),
            );
        }

        if ($result->generated !== null && $result->generated['file'] !== null) {
            $lines[] = sprintf('::notice title=%s::%s', GithubRenderer::property('Schema drift: migration generated'), GithubRenderer::data($this->generatedLine($result->generated)));
        }

        foreach ($result->errors as ['error' => $error]) {
            $lines[] = sprintf('::error title=%s::%s', GithubRenderer::property('ERROR '.$error->code), GithubRenderer::data(ErrorMessages::for($error->code)));
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /** @return array{string, string} subject and detail */
    private function describe(Difference $d): array
    {
        $details = fn (array $only = []) => implode('; ', array_map(
            fn (string $attribute) => isset($d->details[$attribute])
                ? sprintf('%s %s, expected %s', str_replace('_', ' ', $attribute), $d->details[$attribute]['actual'] ?? 'none', $d->details[$attribute]['expected'] ?? 'none')
                : str_replace('_', ' ', $attribute).' differs',
            $only === [] ? $d->attributes : $only,
        ));

        return match ($d->object) {
            'table' => [$d->table, $d->kind === Difference::DIFFERENT ? $details() : (string) $d->description],
            'column' => [
                $d->table.'.'.$d->name,
                $d->kind === Difference::DIFFERENT ? $details() : (string) ($d->details['type'][$d->kind === Difference::EXTRA ? 'actual' : 'expected'] ?? ''),
            ],
            'index' => [
                sprintf('%s (%s)', $d->table, $d->details['columns'][$d->kind === Difference::EXTRA ? 'actual' : 'expected'] ?? ''),
                trim(($d->description === 'index' ? '' : $d->description.' · ').'name '.$d->name, ' ·'),
            ],
            default => [
                $d->table.' '.$d->description,
                $d->kind === Difference::DIFFERENT ? $details() : '',
            ],
        };
    }

    /** @param  array{file: string|null, adopted: int, todos: int}  $generated */
    private function generatedLine(array $generated): string
    {
        if ($generated['file'] === null) {
            return 'Nothing to generate: no table, column, index or foreign key exists only here.';
        }

        return sprintf(
            'Generated %s (not run): %d object%s adopted, %d TODO%s. Review it before committing.',
            $generated['file'], $generated['adopted'], $generated['adopted'] === 1 ? '' : 's', $generated['todos'], $generated['todos'] === 1 ? '' : 's',
        );
    }

    private static function object(string $object): string
    {
        return str_replace('_', ' ', $object);
    }

    private function count(DriftResult $result, string $kind): int
    {
        return count(array_filter($result->differences, fn (Difference $d) => $d->kind === $kind));
    }

    private function hasExtraTables(DriftResult $result): bool
    {
        foreach ($result->differences as $d) {
            if ($d->kind === Difference::EXTRA && $d->object === 'table') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $environment
     * @return array<string, mixed>
     */
    private function environment(array $environment): array
    {
        $out = [];
        if (isset($environment['driver'])) {
            $out['driver'] = $environment['driver'];
        }
        foreach (['connection', 'against'] as $side) {
            if (isset($environment[$side]) && is_array($environment[$side])) {
                $out[$side] = array_intersect_key($environment[$side], array_flip(self::CONNECTION_KEYS));
            }
        }

        return $out;
    }
}
