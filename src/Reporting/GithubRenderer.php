<?php

namespace IsmailElbery\MigrationDataCheck\Reporting;

use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Data\Severity;
use IsmailElbery\MigrationDataCheck\Rules\Rule;

/**
 * GitHub Actions workflow commands: one annotation per finding and error.
 * CONFLICT and ERROR become ::error, REVIEW becomes ::warning.
 * GitHub limits how many annotations it shows per step; the JSON report
 * stays the source of truth.
 */
final class GithubRenderer
{
    /** @param  string  $path  the migration path relative to the repository root */
    public function render(InspectionResult $result, string $path): string
    {
        $lines = [];

        foreach ($result->findings as $finding) {
            $rule = Rule::from($finding->code);
            $lines[] = $this->command(
                $finding->severity === Severity::Review ? 'warning' : 'error',
                $path, $finding->line, $finding->code.' '.$rule->title(),
                $finding->message.'. '.$finding->remediation,
            );
        }

        foreach ($result->errors as $error) {
            $lines[] = $this->command('error', $path, $error->line, 'ERROR '.$error->code, ErrorMessages::for($error->code));
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    private function command(string $level, string $path, ?int $line, string $title, string $message): string
    {
        $properties = ['file='.self::property($path)];
        if ($line !== null) {
            $properties[] = 'line='.$line;
        }
        $properties[] = 'title='.self::property($title);

        return '::'.$level.' '.implode(',', $properties).'::'.self::data($message);
    }

    public static function data(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    public static function property(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], self::data($value));
    }
}
