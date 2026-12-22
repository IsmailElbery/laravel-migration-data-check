<?php

namespace IsmailElbery\MigrationDataCheck\Data;

final readonly class ExecutionSummary
{
    public function __construct(
        public int $detected,
        public int $supported,
        public int $skipped,
        public int $planned,
        public int $completed,
        public int $queries,
        public float $elapsedMs,
    ) {}
}
