<?php

namespace IsmailElbery\MigrationDataCheck\Data;

final readonly class Finding
{
    /**
     * @param  list<string>  $attributes  e.g. the modifiers DC004 says will be dropped
     * @param  string|null  $reason  a fixed reason code, e.g. "missing_column"
     */
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $message,
        public string $remediation,
        public ?string $table = null,
        public ?string $column = null,
        public ?int $line = null,
        public array $attributes = [],
        public ?string $reason = null,
    ) {}
}
