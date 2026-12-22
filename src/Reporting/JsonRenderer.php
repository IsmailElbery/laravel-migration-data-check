<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\Severity;
use IsmailElbery\MigrationDataCheck\Rules\Rule;

final class JsonRenderer
{
    public const SCHEMA_VERSION = 1;

    /** Environment keys allowed in reports. */
    private const ENVIRONMENT_KEYS = [
        'migration_connection', 'migration_strict_mode', 'mode_source', 'mysql_version',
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
            'errors' => array_map(fn (InspectionError $e) => [
                'phase' => $e->phase,
                'code' => $e->code,
                'rule' => $e->rule,
                'line' => $e->line,
                'message' => ErrorMessages::for($e->code),
            ], $result->errors),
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
            'findings' => array_map(fn (Finding $f) => array_filter([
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
            ], fn ($value) => $value !== null && $value !== []), $result->findings),
        ];
    }

    public function render(InspectionResult $result): string
    {
        return json_encode($this->toArray($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }
}
