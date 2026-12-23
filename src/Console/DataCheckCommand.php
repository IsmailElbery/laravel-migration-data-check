<?php

namespace IsmailElbery\MigrationDataCheck\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use IsmailElbery\MigrationDataCheck\Analyzer;
use IsmailElbery\MigrationDataCheck\Data\Coverage;
use IsmailElbery\MigrationDataCheck\Data\PendingResult;
use IsmailElbery\MigrationDataCheck\Data\Status;
use IsmailElbery\MigrationDataCheck\PendingAnalyzer;
use IsmailElbery\MigrationDataCheck\Data\InspectionError;
use IsmailElbery\MigrationDataCheck\Data\InspectionResult;
use IsmailElbery\MigrationDataCheck\Inspection\Inspector;
use IsmailElbery\MigrationDataCheck\Reporting\ErrorMessages;
use IsmailElbery\MigrationDataCheck\Reporting\GithubRenderer;
use IsmailElbery\MigrationDataCheck\Reporting\JsonRenderer;
use IsmailElbery\MigrationDataCheck\Reporting\TextRenderer;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class DataCheckCommand extends Command
{
    protected $signature = 'migration:data-check
        {--file= : Basename of one migration in database/migrations}
        {--pending : Check every pending migration, in the order migrate runs them}
        {--connection= : Dedicated read-only MySQL or PostgreSQL connection used to inspect the data}
        {--migration-connection= : Connection the migration will run on (must match migrate --database); defaults to database.default}
        {--format=text : text, json or github}
        {--path-prefix= : Repository-relative directory of the Laravel app, for GitHub annotations}
        {--allow-review : Exit 0 instead of 2 when the result is REVIEW}';

    protected $description = 'Check whether existing data satisfies the constraints pending migrations will add (read-only).';

    public function handle(DatabaseManager $manager): int
    {
        $format = $this->option('format');
        $allowReview = (bool) $this->option('allow-review');
        $file = $this->option('file');
        $display = is_string($file) ? 'database/migrations/'.$file : '';

        if (! in_array($format, ['text', 'json', 'github'], true)) {
            return $this->report(Analyzer::failed($display, $allowReview, new InspectionError('input', 'INVALID_ARGUMENTS')), 'text', null);
        }

        if ($this->option('pending')) {
            return $file === null
                ? $this->pending($manager, $format, $allowReview)
                : $this->report(Analyzer::failed($display, $allowReview, new InspectionError('input', 'INVALID_ARGUMENTS')), $format, null);
        }

        try {
            $inspection = $this->option('connection');
            $target = $this->option('migration-connection') ?? $this->laravel['config']->get('database.default');

            if (! is_string($file) || ! self::isBasename($file) || ! is_string($inspection) || $inspection === '' || ! is_string($target) || $target === '') {
                return $this->report(Analyzer::failed($display, $allowReview, new InspectionError('input', 'INVALID_ARGUMENTS')), $format, null);
            }

            $directory = realpath($this->laravel->databasePath('migrations'));
            $path = realpath($this->laravel->databasePath('migrations').DIRECTORY_SEPARATOR.$file);

            if ($directory === false || $path === false || ! is_file($path)) {
                return $this->report(Analyzer::failed($display, $allowReview, new InspectionError('input', 'FILE_NOT_FOUND')), $format, null);
            }

            if (! str_starts_with($path, $directory.DIRECTORY_SEPARATOR)) {
                return $this->report(Analyzer::failed($display, $allowReview, new InspectionError('input', 'FILE_OUTSIDE_MIGRATIONS')), $format, null);
            }

            $analyzer = new Analyzer($this->laravel['config'], new Inspector($manager));
            $result = $analyzer->analyze($path, $display, $inspection, $target, $allowReview);
        } catch (Throwable) {
            // Exception messages can carry SQL, values or credentials: never print them.
            $result = Analyzer::failed($display, $allowReview, new InspectionError('internal', 'INTERNAL_ERROR'));
            $path = null;
        }

        return $this->report($result, $format, $path ?? null);
    }

    private function report(InspectionResult $result, string $format, ?string $path): int
    {
        $stdout = $this->output->getOutput();
        $stderr = $stdout instanceof ConsoleOutputInterface ? $stdout->getErrorOutput() : $stdout;

        $machine = match ($format) {
            'json' => (new JsonRenderer)->render($result),
            'github' => (new GithubRenderer)->render($result, $this->annotationPath($result->file, $path)),
            default => (new TextRenderer)->render($result),
        };

        $stdout->write($machine, false, OutputInterface::OUTPUT_RAW);

        // Machine formats keep stdout clean; a short diagnostic goes to stderr.
        if ($format !== 'text') {
            $line = sprintf('migration:data-check %s (exit %d)', $result->status->value, $result->exitCode());
            foreach ($result->errors as $error) {
                $line .= "\n  ".$error->code.': '.ErrorMessages::for($error->code);
            }
            $stderr->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        return $result->exitCode();
    }

    private function pending(DatabaseManager $manager, string $format, bool $allowReview): int
    {
        $paths = [];

        try {
            $inspection = $this->option('connection');
            $target = $this->option('migration-connection') ?? $this->laravel['config']->get('database.default');

            if (! is_string($inspection) || $inspection === '' || ! is_string($target) || $target === '') {
                return $this->report(Analyzer::failed('', $allowReview, new InspectionError('input', 'INVALID_ARGUMENTS')), $format, null);
            }

            // Exactly the files migrate would consider, in its order.
            $migrator = $this->laravel['migrator'];
            $files = [];
            foreach ($migrator->getMigrationFiles(array_merge([$this->laravel->databasePath('migrations')], $migrator->paths())) as $name => $path) {
                $real = realpath($path);
                if ($real !== false && is_file($real)) {
                    $display = $this->displayPath($real);
                    $files[$name] = [$real, $display];
                    $paths[$display] = $real;
                }
            }

            $schemaDump = null;
            foreach (['dump', 'sql'] as $extension) {
                $candidate = $this->laravel->databasePath("schema/{$target}-schema.{$extension}");
                if (is_file($candidate)) {
                    $schemaDump = $candidate;
                    break;
                }
            }

            $inspector = new Inspector($manager);
            $result = (new PendingAnalyzer(new Analyzer($this->laravel['config'], $inspector), $inspector))
                ->analyze($files, $inspection, $target, $allowReview, $schemaDump);
        } catch (Throwable) {
            // Exception messages can carry SQL, values or credentials: never print them.
            $result = new PendingResult(Status::Error, $allowReview, Coverage::None, [], [], [new InspectionError('internal', 'INTERNAL_ERROR')], 0, 0.0, []);
        }

        $stdout = $this->output->getOutput();
        $stderr = $stdout instanceof ConsoleOutputInterface ? $stdout->getErrorOutput() : $stdout;

        $machine = match ($format) {
            'json' => (new JsonRenderer)->renderPending($result),
            'github' => (new GithubRenderer)->renderPending($result, fn (string $display) => $this->annotationPath($display, $paths[$display] ?? null)),
            default => (new TextRenderer)->renderPending($result),
        };

        $stdout->write($machine, false, OutputInterface::OUTPUT_RAW);

        if ($format !== 'text') {
            $line = sprintf('migration:data-check %s (exit %d), %d pending', $result->status->value, $result->exitCode(), count($result->files));
            foreach ($result->errors as $error) {
                $line .= "\n  ".$error->code.': '.ErrorMessages::for($error->code);
            }
            $stderr->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        return $result->exitCode();
    }

    /** Paths in reports are relative to the application root, with forward slashes. */
    private function displayPath(string $real): string
    {
        $root = realpath($this->laravel->basePath());

        if ($root !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            return str_replace('\\', '/', substr($real, strlen($root) + 1));
        }

        return 'database/migrations/'.basename($real);
    }

    /** Annotation paths must be relative to the repository root. */
    private function annotationPath(string $display, ?string $path): string
    {
        $prefix = $this->option('path-prefix');

        if (is_string($prefix) && trim($prefix, '/\\') !== '') {
            return trim(str_replace('\\', '/', $prefix), '/').'/'.$display;
        }

        $workspace = getenv('GITHUB_WORKSPACE');

        if ($path !== null && is_string($workspace) && $workspace !== '' && ($root = realpath($workspace)) !== false
            && str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            return str_replace('\\', '/', substr($path, strlen($root) + 1));
        }

        return $display;
    }

    private static function isBasename(string $file): bool
    {
        return $file !== '' && $file === basename($file) && ! str_contains($file, '\\')
            && $file !== '.' && $file !== '..' && str_ends_with($file, '.php');
    }
}
