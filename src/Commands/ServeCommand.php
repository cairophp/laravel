<?php

declare(strict_types=1);

namespace Cairo\Laravel\Commands;

use Cairo\Laravel\ServerState;
use Cairo\Laravel\Settings;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Runs `cairo serve server.php` for the app, with config/cairo.php and what the options say over it. */
#[AsCommand(name: 'cairo:serve')]
final class ServeCommand extends Command implements SignalableCommandInterface
{
    /** @var string */
    protected $signature = 'cairo:serve
                    {--host= : The IP address the server binds to}
                    {--port= : The port the server listens on}
                    {--threads= : The number of PHP threads, each with one booted app (auto: one for each CPU)}
                    {--in-flight= : The requests each thread runs at once}
                    {--max-requests= : The requests for each of them before the thread is replaced (0: never)}
                    {--timeout= : The seconds a request may take}
                    {--pool= : Connections from pools of the thread: request, statement or off}
                    {--pool-max= : The connections a thread opens to one server}
                    {--warm=* : A path that each thread requests once before it serves (repeat it for more)}
                    {--warm-framework= : off: no thread requests a page the app does not have before it serves}
                    {--stop-when-client-leaves : Stop a request at its next wait once its client is gone}
                    {--max-queue-wait= : The seconds a request may wait for its turn before it gets a 503 (0: no limit)}
                    {--leaks : Log what the requests share and one of them changed}
                    {--watch : Reload the app when its files change}
                    {--binary= : The path to the cairo binary}';

    /** @var string */
    protected $description = 'Serve the app on Cairo: one booted app for each thread, a new world on it for each request';

    private ?Process $server = null;

    public function handle(): int
    {
        $binary = $this->option('binary') ?: env('CAIRO_BINARY')
            ?: (new ExecutableFinder())->find('cairo', null, [base_path()]);
        if (!is_string($binary) || !is_executable($binary)) {
            $this->components->error('The cairo binary was not found: put it on PATH or in the project root, or pass --binary.');
            return 1;
        }
        if (!is_file(base_path('server.php'))) {
            $this->components->error('This app has no server.php: run `php artisan cairo:install` first.');
            return 1;
        }
        $env = $this->told();
        try {
            $settings = Settings::from((array) config('cairo', []), $env);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());
            return 1;
        }
        $state = ServerState::of($this->laravel);
        if (($running = $state->running()) !== null) {
            $this->components->error("A server is running already (process {$running['pid']}, {$running['address']}): stop it with `php artisan cairo:stop`.");
            return 1;
        }

        $command = [$binary, 'serve', base_path('server.php'), ...($this->option('watch') ? ['--watch'] : [])];
        $this->server = new Process($command, base_path(), $env + [
            'APP_ENV' => app()->environment(),
            'APP_BASE_PATH' => base_path(),
            'CAIRO_LARAVEL_VERBOSE' => $this->output->isVerbose() ? '1' : '',
        ], null, null);
        $this->server->start();
        // The server of an app's cairo.yml listens where the file says, whatever the options are.
        $address = is_file(base_path('cairo.yml')) ? 'the address of cairo.yml' : $settings->address();
        $state->write((int) $this->server->getPid(), $address);
        $on = $address === $settings->address() ? "http://{$address}" : $address;
        $this->components->info("Server running on {$on} (one app for each thread, a new world for each request).");
        try {
            foreach ($this->server as $output) {
                $this->output->write($output);
            }
        } finally {
            $state->forget();
        }
        return $this->server->getExitCode() ?? 0;
    }

    /** @return array<string, string> what the options say, as the server's environment has it (Settings::OPTIONS) */
    private function told(): array
    {
        $env = [];
        foreach (Settings::OPTIONS as $key => $variable) {
            $value = $this->option(str_replace('_', '-', $key));
            if ($value === true) {
                $env[$variable] = '1';
            } elseif (is_string($value) && $value !== '') {
                $env[$variable] = $value;
            } elseif (is_array($value) && $value !== []) {
                $env[$variable] = implode(',', $value);
            }
        }
        return $env;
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
