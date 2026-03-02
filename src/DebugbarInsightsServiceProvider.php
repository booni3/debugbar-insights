<?php

declare(strict_types=1);

namespace ProfileStudio\DebugbarInsights;

use Illuminate\Support\ServiceProvider;

class DebugbarInsightsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                Commands\DebugbarLatestCommand::class,
                Commands\DebugbarQueriesCommand::class,
                Commands\DebugbarTailCommand::class,
            ]);
        }
    }
}
