<?php

declare(strict_types=1);

namespace Cairo\Laravel\Commands;

use Cairo\Laravel\ServerState;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cairo:reload')]
final class ReloadCommand extends Command
{
    /** @var string */
    protected $signature = 'cairo:reload';

    /** @var string */
    protected $description = 'Have the running server load the app again: new threads boot the new code';

    public function handle(): int
    {
        $state = ServerState::of($this->laravel);
        $running = $state->running();
        if ($running === null || !$state->signal('USR1')) {
            $this->components->error('No server that `php artisan cairo:serve` started is running.');
            return 1;
        }
        $this->components->info("The server (process {$running['pid']}, {$running['address']}) is reloading: new threads boot the app again, and the requests in flight end on the old ones.");
        return 0;
    }
}
