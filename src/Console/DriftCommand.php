<?php

namespace IsmailElbery\MigrationDataCheck\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use IsmailElbery\MigrationDataCheck\Drift\DriftAnalyzer;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Drift\DriftResult;
use IsmailElbery\MigrationDataCheck\Drift\MigrationWriter;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;
use IsmailElbery\MigrationDataCheck\Reporting\DriftRenderer;
use IsmailElbery\MigrationDataCheck\Reporting\ErrorMessages;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class DriftCommand extends Command
{
    protected $signature = 'migration:drift
        {--connection= : Dedicated read-only connection to the database to inspect}
        {--against= : Connection to a database built only by migrate from the migration files}
        {--ignore-table=* : Table name or pattern ("telescope_*") to leave out; repeatable}
        {--format=text : text, json or github}
        {--allow-drift : Exit 0 instead of 1 when drift is found}
        {--generate : Write a guarded migration (not run) that adopts what exists only in --connection}';

    protected $description = 'Compare a database schema with one built from the migration files (read-only, catalog only).';

    /** Table names and shell patterns ("*", "?") only. */
    private const PATTERN = '/\A[A-Za-z0-9_*?]{1,64}\z/';

    public function handle(DatabaseManager $manager): int
    {
        $format = $this->option('format');
        $allowDrift = (bool) $this->option('allow-drift');
        $connection = $this->option('connection');
        $against = $this->option('against');
        $ignore = $this->option('ignore-table');

        $names = [is_string($connection) ? $connection : '', is_string($against) ? $against : ''];

        if (! in_array($format, ['text', 'json', 'github'], true)) {
            return $this->report(DriftResult::failed(...$names, ...[$allowDrift, 'INVALID_ARGUMENTS']), 'text');
        }

        if ($names[0] === '' || $names[1] === '' || ! is_array($ignore)
            || array_filter($ignore, fn ($p) => ! is_string($p) || preg_match(self::PATTERN, $p) !== 1) !== []) {
            return $this->report(DriftResult::failed(...$names, ...[$allowDrift, 'INVALID_ARGUMENTS']), $format);
        }

        try {
            $result = (new DriftAnalyzer($this->laravel['config'], new Inspector($manager)))
                ->analyze($names[0], $names[1], array_values($ignore), $allowDrift);

            if ($this->option('generate')) {
                $result = $this->generate($result);
            }
        } catch (Throwable) {
            // Exception messages can carry SQL, values or credentials: never print them.
            $result = DriftResult::failed($names[0], $names[1], $allowDrift, 'INTERNAL_ERROR', phase: 'internal');
        }

        return $this->report($result, $format);
    }

    /**
     * Writes the migration with a new name; never overwrites a file and never
     * runs it. Only after a complete comparison: not after an ERROR.
     */
    private function generate(DriftResult $result): DriftResult
    {
        if ($result->status !== DriftResult::DRIFT || $result->actualSchema === null) {
            return $result->status === DriftResult::PASS ? $result->withGenerated(['file' => null, 'adopted' => 0, 'todos' => 0]) : $result;
        }

        $driver = (string) ($result->environment['driver'] ?? '');
        $written = (new MigrationWriter($driver))->write($result, $result->actualSchema, date('Y-m-d H:i:s'));

        if ($written === null) {
            return $result->withGenerated(['file' => null, 'adopted' => 0, 'todos' => 0]);
        }

        $name = date('Y_m_d_His').'_adopt_schema_drift.php';
        $path = $this->laravel->databasePath('migrations').DIRECTORY_SEPARATOR.$name;

        // "x": fails when the file exists, so nothing is ever overwritten.
        $handle = @fopen($path, 'x');
        if ($handle === false || @fwrite($handle, $written['source']) !== strlen($written['source']) || ! @fclose($handle)) {
            return $result->withError(new InspectionError('generate', 'GENERATE_FAILED'));
        }

        return $result->withGenerated(['file' => 'database/migrations/'.$name, 'adopted' => $written['adopted'], 'todos' => $written['todos']]);
    }

    private function report(DriftResult $result, string $format): int
    {
        $stdout = $this->output->getOutput();
        $stderr = $stdout instanceof ConsoleOutputInterface ? $stdout->getErrorOutput() : $stdout;
        $renderer = new DriftRenderer;

        $stdout->write(match ($format) {
            'json' => $renderer->json($result),
            'github' => $renderer->github($result),
            default => $renderer->text($result),
        }, false, OutputInterface::OUTPUT_RAW);

        // Machine formats keep stdout clean; a short diagnostic goes to stderr.
        if ($format !== 'text') {
            $line = sprintf('migration:drift %s (exit %d), %d differences', $result->status, $result->exitCode(), count($result->differences));
            foreach ($result->errors as ['error' => $error]) {
                $line .= "\n  ".$error->code.': '.ErrorMessages::for($error->code);
            }
            $stderr->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        return $result->exitCode();
    }
}
