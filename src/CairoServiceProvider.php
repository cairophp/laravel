<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Illuminate\Support\ServiceProvider;

final class CairoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Commands\SharedCommand::class]);
        }
    }
}
