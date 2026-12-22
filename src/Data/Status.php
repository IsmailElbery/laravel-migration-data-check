<?php

namespace IsmailElbery\MigrationDataCheck\Data;

enum Status: string
{
    case Pass = 'PASS';
    case Conflict = 'CONFLICT';
    case Review = 'REVIEW';
    case Error = 'ERROR';

    /** The exit code is always derived from the status, never stored. */
    public function exitCode(bool $allowReview): int
    {
        return match ($this) {
            self::Pass => 0,
            self::Conflict => 1,
            self::Review => $allowReview ? 0 : 2,
            self::Error => 3,
        };
    }
}
