<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * How many planned checks produced trustworthy results. See "Coverage" in the README.
 */
enum Coverage: string
{
    case Complete = 'complete';
    case Partial = 'partial';
    case None = 'none';
}
