<?php

namespace IsmailElbery\MigrationDataCheck\Data;

final readonly class InspectionResult
{
    /**
     * @param  list<Finding>  $findings
     * @param  list<InspectionError>  $errors
     * @param  array<string, string|int|null>  $environment  allowlisted keys only
     */
    public function __construct(
        public string $file,
        public Status $status,
        public bool $allowReview,
        public Coverage $coverage,
        public ExecutionSummary $summary,
        public array $findings,
        public array $errors,
        public array $environment,
    ) {}

    public function exitCode(): int
    {
        return $this->status->exitCode($this->allowReview);
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function count(Severity $severity): int
    {
        return count(array_filter($this->findings, fn (Finding $f) => $f->severity === $severity));
    }
}
