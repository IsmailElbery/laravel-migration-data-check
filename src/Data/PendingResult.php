<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * Every pending migration, checked in the order migrate will run them,
 * inside one snapshot.
 */
final readonly class PendingResult
{
    /**
     * @param  list<InspectionResult>  $files
     * @param  list<Finding>  $findings  findings about the whole run, e.g. DC100
     * @param  list<InspectionError>  $errors  errors not tied to one file
     * @param  array<string, string|int|null>  $environment
     */
    public function __construct(
        public Status $status,
        public bool $allowReview,
        public Coverage $coverage,
        public array $files,
        public array $findings,
        public array $errors,
        public int $queries,
        public float $elapsedMs,
        public array $environment,
    ) {}

    public function exitCode(): int
    {
        return $this->status->exitCode($this->allowReview);
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [] || array_filter($this->files, fn (InspectionResult $f) => $f->hasErrors()) !== [];
    }

    public function count(Severity $severity): int
    {
        return array_sum(array_map(fn (InspectionResult $f) => $f->count($severity), $this->files))
            + count(array_filter($this->findings, fn (Finding $f) => $f->severity === $severity));
    }

    public function errorCount(): int
    {
        return count($this->errors) + array_sum(array_map(fn (InspectionResult $f) => count($f->errors), $this->files));
    }
}
