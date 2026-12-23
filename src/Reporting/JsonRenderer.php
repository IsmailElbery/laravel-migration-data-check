<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\PendingResult;
use IsmailElbery\MigrationDataCheck\Data\Severity;
use IsmailElbery\MigrationDataCheck\Rules\Rule;

final class JsonRenderer
{
    public const SCHEMA_VERSION = 1;

    /** Environment keys allowed in reports. */
    private const ENVIRONMENT_KEYS = [
        'driver', 'migration_connection', 'migration_strict_mode', 'mode_source', 'mysql_version', 'postgres_version',
        'snapshot', 'replica_lag_seconds', 'replica_lag_source',
    ];

    /** @return array<string, mixed> */
    public function toArray(InspectionResult $result): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'file' => $result->file,
            'status' => $result->status->value,
            'exit_code' => $result->exitCode(),
            'coverage' => $result->coverage->value,
            'has_errors' => $result->hasErrors(),
            'errors' => array_map($this->error(...), $result->errors),
            'operations_detected' => $result->summary->detected,
            'operations_supported' => $result->summary->supported,
            'operations_skipped' => $result->summary->skipped,
            'checks_planned' => $result->summary->planned,
            'checks_completed' => $result->summary->completed,
            'summary' => [
                'conflicts' => $result->count(Severity::Conflict),
                'reviews' => $result->count(Severity::Review),
                'errors' => count($result->errors),
                'queries' => $result->summary->queries,
                'elapsed_ms' => $result->summary->elapsedMs,
            ],
            'environment' => array_intersect_key($result->environment, array_flip(self::ENVIRONMENT_KEYS)),
            'findings' => array_map($this->finding(...), $result->findings),
        ];
    }

    /**
     * --pending: the run's status, then one object per file in run order,
     * each shaped like a --file report without schema_version and environment.
     *
     * @return array<string, mixed>
     */
    public function pendingToArray(PendingResult $result): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'mode' => 'pending',
            'status' => $result->status->value,
            'exit_code' => $result->exitCode(),
            'coverage' => $result->coverage->value,
            'has_errors' => $result->hasErrors(),
            'errors' => array_map($this->error(...), $result->errors),
            'findings' => array_map($this->finding(...), $result->findings),
            'files' => array_map(function (InspectionResult $file) {
                $object = $this->toArray($file);
                unset($object['schema_version'], $object['environment'], $object['summary']['queries'], $object['summary']['elapsed_ms']);

                return $object;
            }, $result->files),
            'summary' => [
                'files' => count($result->files),
                'conflicts' => $result->count(Severity::Conflict),
                'reviews' => $result->count(Severity::Review),
                'errors' => $result->errorCount(),
                'queries' => $result->queries,
                'elapsed_ms' => $result->elapsedMs,
            ],
            'environment' => array_intersect_key($result->environment, array_flip(self::ENVIRONMENT_KEYS)),
        ];
    }

    public function renderPending(PendingResult $result): string
    {
        return json_encode($this->pendingToArray($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }

    /** @return array<string, mixed> */
    private function error(InspectionError $e): array
    {
        $error = [
            'phase' => $e->phase,
            'code' => $e->code,
            'rule' => $e->rule,
            'line' => $e->line,
            'message' => ErrorMessages::for($e->code),
        ];

        // Only --pending attributes errors to files; --file output is unchanged.
        return $e->file === null ? $error : ['file' => $e->file] + $error;
    }

    /** @return array<string, mixed> */
    private function finding(Finding $f): array
    {
        return array_filter([
            'code' => $f->code,
            'title' => Rule::from($f->code)->title(),
            'status' => $f->severity->value,
            'table' => $f->table,
            'column' => $f->column,
            'line' => $f->line,
            'reason' => $f->reason,
            'attributes' => $f->attributes,
            'message' => $f->message,
            'remediation' => $f->remediation,
            'docs' => Rule::from($f->code)->docsUrl(),
        ], fn ($value) => $value !== null && $value !== []);
    }

    public function render(InspectionResult $result): string
    {
        return json_encode($this->toArray($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }
}
