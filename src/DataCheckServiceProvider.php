<?php

namespace IsmailElbery\MigrationDataCheck;

use Illuminate\Support\ServiceProvider;
use IsmailElbery\MigrationDataCheck\Console\DataCheckCommand;

final class DataCheckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DataCheckCommand::class]);
        }
    }
}
