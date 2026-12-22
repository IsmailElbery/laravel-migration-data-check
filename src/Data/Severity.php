<?php

namespace IsmailElbery\MigrationDataCheck\Data;

enum Severity: string
{
    case Conflict = 'CONFLICT';
    case Review = 'REVIEW';
    case Error = 'ERROR';
}
