<?php

namespace IsmailElbery\MigrationDataCheck;

use Illuminate\Support\ServiceProvider;
use IsmailElbery\MigrationDataCheck\Console\DataCheckCommand;
use IsmailElbery\MigrationDataCheck\Console\DriftCommand;

final class DataCheckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DataCheckCommand::class, DriftCommand::class]);
        }
    }
}
