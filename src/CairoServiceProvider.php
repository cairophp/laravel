<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Illuminate\Support\ServiceProvider;

final class CairoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/cairo.php', 'cairo');
    }

    public function boot(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }
        $this->publishes([__DIR__ . '/../stubs/server.php' => $this->app->basePath('server.php')], 'cairo-server');
        $this->publishes([__DIR__ . '/../config/cairo.php' => $this->app->configPath('cairo.php')], 'cairo-config');
        $this->commands([
            Commands\InstallCommand::class,
            Commands\ServeCommand::class,
            Commands\ReloadCommand::class,
            Commands\StopCommand::class,
            Commands\StatusCommand::class,
        ]);
    }
}
