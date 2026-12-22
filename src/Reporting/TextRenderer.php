<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\Status;
use IsmailElbery\MigrationDataCheck\Rules\Rule;

final class TextRenderer
{
    public function render(InspectionResult $result): string
    {
        $s = $result->summary;
        $out = [];
        $out[] = 'Migration data check: '.$result->file;
        $out[] = sprintf(
            'Status: %s (exit %d) · coverage %s · %d/%d checks · %d operations (%d supported, %d skipped) · %d queries · %s ms',
            $result->status->value, $result->exitCode(), $result->coverage->value,
            $s->completed, $s->planned, $s->detected, $s->supported, $s->skipped, $s->queries, $s->elapsedMs,
        );

        if ($result->findings !== []) {
            $out[] = '';
            foreach ($result->findings as $f) {
                $rule = Rule::from($f->code);
                $out[] = sprintf('  %-8s  %s %s%s', $f->severity->value, $f->code, $rule->title(), $f->line === null ? '' : '  line '.$f->line);
                $out[] = '            '.$f->message;
                $out[] = '            Fix: '.$f->remediation;
                $out[] = '            Docs: '.$rule->docsUrl();
            }
        }

        if ($result->errors !== []) {
            $out[] = '';
            $out[] = 'Errors:';
            foreach ($result->errors as $e) {
                $where = $e->rule === null ? '' : " ({$e->rule}".($e->line === null ? '' : ", line {$e->line}").')';
                $out[] = sprintf('  [%s] %s%s: %s', $e->phase, $e->code, $where, ErrorMessages::for($e->code));
            }
        }

        $env = $result->environment;
        if ($env !== []) {
            $out[] = '';
            $out[] = sprintf(
                'Environment: migration connection "%s" · strict mode %s (%s) · %s · replica lag %s',
                $env['migration_connection'] ?? '?', $env['migration_strict_mode'] ?? 'unknown', $env['mode_source'] ?? 'unknown',
                isset($env['snapshot']) ? 'snapshot '.$env['snapshot'] : 'no snapshot taken',
                ($env['replica_lag_seconds'] ?? null) === null ? ($env['replica_lag_source'] ?? 'unknown') : $env['replica_lag_seconds'].'s',
            );
        }

        if ($result->status === Status::Pass) {
            $out[] = '';
            $out[] = 'PASS means the implemented checks found no conflicts in the inspected data. Concurrent writes, privileges,';
            $out[] = 'disk space and differences between this database and production can still make the migration fail.';
        }

        return implode("\n", $out)."\n";
    }
}
