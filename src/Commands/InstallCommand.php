<?php

declare(strict_types=1);

namespace Cairo\Laravel\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Process\ExecutableFinder;

/** Publishes server.php and config/cairo.php into the app. */
#[AsCommand(name: 'cairo:install')]
final class InstallCommand extends Command
{
    /** @var string */
    protected $signature = 'cairo:install {--force : Overwrite the files that are there}';

    /** @var string */
    protected $description = 'Publish server.php (the Cairo declaration of the app) and config/cairo.php';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => ['cairo-server', 'cairo-config'], '--force' => (bool) $this->option('force')]);
        if ((new ExecutableFinder())->find('cairo', null, [base_path()]) === null) {
            $this->components->warn('The cairo binary is not on PATH or in the project root: get it from https://github.com/cairophp/cairo/releases, or pass --binary to cairo:serve.');
        }
        $this->components->info('Serve the app with `php artisan cairo:serve`.');
        return 0;
    }
}
