<?php

declare(strict_types=1);

namespace Cairo\Laravel\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** EXPERIMENT: serves the app with one booted app for each PHP thread. */
#[AsCommand(name: 'cairo:shared')]
final class SharedCommand extends Command implements SignalableCommandInterface
{
    /** @var string */
    protected $signature = 'cairo:shared
                    {--host=127.0.0.1 : The IP address the server should bind to}
                    {--port=8000 : The port the server should be available on}
                    {--workers=auto : The number of PHP threads, each with one booted app}
                    {--concurrency=8 : The requests each thread runs at once}
                    {--max-requests=500 : The number of requests for each of them before the thread is replaced}
                    {--serve=octane : octane, kernel or router (worlds), copies or copy (no worlds: a copy of the app that is used again, or a new one for each request)}
                    {--pool= : Database connections and Redis clients from pools of the thread: request (a request keeps its database connection) or statement (it goes back after each statement, as in Go)}
                    {--pool-max= : The connections a thread opens to one server (the concurrency)}
                    {--binary= : The path to the cairo binary}';

    /** @var string */
    protected $description = 'EXPERIMENT: serve the app on Cairo with one booted app for all the requests of a thread';

    private ?Process $server = null;

    public function handle(): int
    {
        $binary = $this->option('binary') ?: ($_ENV['CAIRO_BINARY'] ?? null)
            ?: (new ExecutableFinder())->find('cairo', null, [base_path()]);
        if (!is_string($binary) || !is_executable($binary)) {
            $this->components->error('The cairo binary was not found: put it on PATH or in the project root, or pass --binary.');
            return 1;
        }
        if (!in_array((string) $this->option('pool'), ['', 'request', 'statement'], true)) {
            $this->components->error('--pool takes request or statement.');
            return 1;
        }
        $this->server = new Process([$binary, 'serve', dirname(__DIR__, 2) . '/bin/shared-worker.php'], base_path(), [
            'APP_ENV' => app()->environment(),
            'APP_BASE_PATH' => base_path(),
            'LARAVEL_OCTANE' => 1,
            'CAIRO_LARAVEL_HOST' => $this->option('host'),
            'CAIRO_LARAVEL_PORT' => $this->option('port'),
            'CAIRO_LARAVEL_WORKERS' => $this->option('workers') === 'auto' ? '' : (string) $this->option('workers'),
            'CAIRO_LARAVEL_CONCURRENCY' => $this->option('concurrency'),
            'CAIRO_LARAVEL_MAX_REQUESTS' => $this->option('max-requests'),
            'CAIRO_LARAVEL_SERVE' => $this->option('serve'),
            'CAIRO_LARAVEL_POOL' => (string) $this->option('pool'),
            'CAIRO_LARAVEL_POOL_MAX' => (string) $this->option('pool-max'),
            'CAIRO_LARAVEL_VERBOSE' => $this->output->isVerbose() ? '1' : '',
            'CAIRO_LARAVEL_PUBLIC_PATH' => public_path(),
        ], null, null);
        $this->server->start();
        $this->components->info("Server running on http://{$this->option('host')}:{$this->option('port')} (one shared app for each thread: an experiment).");
        foreach ($this->server as $output) {
            $this->output->write($output);
        }
        return $this->server->getExitCode() ?? 0;
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return defined('SIGINT') ? [SIGINT, SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->server?->signal(SIGTERM);
        return false;   // keep running until Cairo has drained its requests
    }
}
