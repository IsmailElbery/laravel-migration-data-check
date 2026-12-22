<?php

namespace IsmailElbery\MigrationDataCheck\Data;

enum StrictMode: string
{
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    case Unknown = 'unknown';
}
