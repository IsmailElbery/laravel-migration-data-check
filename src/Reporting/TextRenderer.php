<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\PendingResult;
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

        array_push($out, ...$this->findings($result->findings), ...$this->errors($result->errors));
        array_push($out, ...$this->environment($result->environment), ...$this->disclaimer($result->status));

        return implode("\n", $out)."\n";
    }

    public function renderPending(PendingResult $result): string
    {
        $out = [];
        $out[] = sprintf('Migration data check: %d pending migration%s', count($result->files), count($result->files) === 1 ? '' : 's');
        $out[] = sprintf(
            'Status: %s (exit %d) · coverage %s · %d queries · %s ms',
            $result->status->value, $result->exitCode(), $result->coverage->value, $result->queries, $result->elapsedMs,
        );

        foreach ($result->files as $file) {
            $s = $file->summary;
            $out[] = '';
            $out[] = sprintf(
                '%s  %s · coverage %s · %d/%d checks · %d operations (%d supported, %d skipped)',
                $file->file, $file->status->value, $file->coverage->value,
                $s->completed, $s->planned, $s->detected, $s->supported, $s->skipped,
            );
            array_push($out, ...array_slice($this->findings($file->findings), 1), ...$this->errors($file->errors));
        }

        if ($result->findings !== [] || $result->errors !== []) {
            $out[] = '';
            $out[] = 'Whole run:';
            array_push($out, ...array_slice($this->findings($result->findings), 1), ...$this->errors($result->errors));
        }

        array_push($out, ...$this->environment($result->environment), ...$this->disclaimer($result->status));

        return implode("\n", $out)."\n";
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<string>
     */
    private function findings(array $findings): array
    {
        if ($findings === []) {
            return [];
        }

        $out = [''];
        foreach ($findings as $f) {
            $rule = Rule::from($f->code);
            $out[] = sprintf('  %-8s  %s %s%s', $f->severity->value, $f->code, $rule->title(), $f->line === null ? '' : '  line '.$f->line);
            $out[] = '            '.$f->message;
            $out[] = '            Fix: '.$f->remediation;
            $out[] = '            Docs: '.$rule->docsUrl();
        }

        return $out;
    }

    /**
     * @param  list<InspectionError>  $errors
     * @return list<string>
     */
    private function errors(array $errors): array
    {
        if ($errors === []) {
            return [];
        }

        $out = ['', 'Errors:'];
        foreach ($errors as $e) {
            $where = $e->rule === null ? '' : " ({$e->rule}".($e->line === null ? '' : ", line {$e->line}").')';
            $out[] = sprintf('  [%s] %s%s: %s', $e->phase, $e->code, $where, ErrorMessages::for($e->code));
        }

        return $out;
    }

    /**
     * @param  array<string, string|int|null>  $env
     * @return list<string>
     */
    private function environment(array $env): array
    {
        if ($env === []) {
            return [];
        }

        return ['', sprintf(
            'Environment: migration connection "%s" · strict mode %s (%s) · %s · replica lag %s',
            $env['migration_connection'] ?? '?', $env['migration_strict_mode'] ?? 'unknown', $env['mode_source'] ?? 'unknown',
            isset($env['snapshot']) ? 'snapshot '.$env['snapshot'] : 'no snapshot taken',
            ($env['replica_lag_seconds'] ?? null) === null ? ($env['replica_lag_source'] ?? 'unknown') : $env['replica_lag_seconds'].'s',
        )];
    }

    /** @return list<string> */
    private function disclaimer(Status $status): array
    {
        if ($status !== Status::Pass) {
            return [];
        }

        return [
            '',
            'PASS means the implemented checks found no conflicts in the inspected data. Concurrent writes, privileges,',
            'disk space and differences between this database and production can still make the migration fail.',
        ];
    }
}
