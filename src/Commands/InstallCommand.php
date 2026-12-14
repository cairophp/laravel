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
        $this->components->bulletList($this->faster());
        return 0;
    }

    /**
     * What makes the app's requests cheaper and only the app can say.
     *
     * @return list<string>
     */
    private function faster(): array
    {
        $faster = ['Name the pages any visitor gets in CAIRO_WARM (CAIRO_WARM=/,/login in .env): each thread requests them once before it serves, and no request builds again what they built.'];
        $database = (array) config('database.connections.' . config('database.default'), []);
        $local = in_array($database['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true) && ($database['unix_socket'] ?? '') === '';
        if ($local && in_array($database['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $faster[] = 'The database is on this machine: over its Unix socket (DB_SOCKET in .env, the path that `SHOW VARIABLES LIKE \'socket\'` names) a page that reads a row measured 4% less CPU than over TCP.';
        }
        return $faster;
    }
}
