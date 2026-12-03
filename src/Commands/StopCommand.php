<?php

declare(strict_types=1);

namespace Cairo\Laravel\Commands;

use Cairo\Laravel\ServerState;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cairo:stop')]
final class StopCommand extends Command
{
    /** @var string */
    protected $signature = 'cairo:stop';

    /** @var string */
    protected $description = 'Stop the running server once the requests it holds have ended';

    public function handle(): int
    {
        $state = ServerState::of($this->laravel);
        $running = $state->running();
        if ($running === null || !$state->signal('TERM')) {
            $this->components->error('No server that `php artisan cairo:serve` started is running.');
            return 1;
        }
        $this->components->info("The server (process {$running['pid']}, {$running['address']}) stops once the requests it holds have ended.");
        return 0;
    }
}
