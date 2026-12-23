<?php

namespace IsmailElbery\MigrationDataCheck\Drift;

use IsmailElbery\MigrationDataCheck\Data\InspectionError;

/** The outcome of one migration:drift run. */
final readonly class DriftResult
{
    public const PASS = 'PASS';

    public const DRIFT = 'DRIFT';

    public const ERROR = 'ERROR';

    /**
     * @param  'PASS'|'DRIFT'|'ERROR'  $status
     * @param  list<Difference>  $differences
     * @param  list<string>  $onlyHere  migrations recorded only in --connection
     * @param  list<string>  $onlyInReference  migrations recorded only in --against
     * @param  list<array{side: 'connection'|'against'|null, error: InspectionError}>  $errors
     * @param  array<string, mixed>  $environment
     * @param  Schema|null  $actualSchema  the inspected catalog, for --generate; never rendered
     * @param  array{file: string|null, adopted: int, todos: int}|null  $generated  null when --generate was not given;
     *                                                                         file null when nothing could be adopted
     */
    public function __construct(
        public string $status,
        public bool $allowDrift,
        public string $connection,
        public string $against,
        public int $tablesCompared,
        public array $differences,
        public array $onlyHere,
        public array $onlyInReference,
        public array $errors,
        public array $environment,
        public float $elapsedMs,
        public ?Schema $actualSchema = null,
        public ?array $generated = null,
    ) {}

    /** @param  array{file: string|null, adopted: int, todos: int}  $generated */
    public function withGenerated(array $generated): self
    {
        return new self(
            $this->status, $this->allowDrift, $this->connection, $this->against, $this->tablesCompared, $this->differences,
            $this->onlyHere, $this->onlyInReference, $this->errors, $this->environment, $this->elapsedMs, $this->actualSchema, $generated,
        );
    }

    /** The run ends in ERROR; what was found is kept in the report. */
    public function withError(InspectionError $error): self
    {
        return new self(
            self::ERROR, $this->allowDrift, $this->connection, $this->against, $this->tablesCompared, $this->differences,
            $this->onlyHere, $this->onlyInReference, [...$this->errors, ['side' => null, 'error' => $error]],
            $this->environment, $this->elapsedMs, $this->actualSchema, $this->generated,
        );
    }

    public static function failed(string $connection, string $against, bool $allowDrift, string $code, ?string $side = null, string $phase = 'input'): self
    {
        return new self(self::ERROR, $allowDrift, $connection, $against, 0, [], [], [], [['side' => $side, 'error' => new InspectionError($phase, $code)]], [], 0.0);
    }

    /** Always derived from the status. */
    public function exitCode(): int
    {
        return match ($this->status) {
            self::PASS => 0,
            self::DRIFT => $this->allowDrift ? 0 : 1,
            default => 3,
        };
    }

    public function historyDiffers(): bool
    {
        return $this->onlyHere !== [] || $this->onlyInReference !== [];
    }
}
