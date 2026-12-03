<?php

declare(strict_types=1);

namespace Cairo\Laravel\Commands;

use Cairo\Laravel\ServerState;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cairo:status')]
final class StatusCommand extends Command
{
    /** @var string */
    protected $signature = 'cairo:status';

    /** @var string */
    protected $description = 'Say whether a server that cairo:serve started is running';

    public function handle(): int
    {
        $running = ServerState::of($this->laravel)->running();
        if ($running === null) {
            $this->components->error('No server that `php artisan cairo:serve` started is running.');
            return 1;
        }
        $this->components->info("The server is running (process {$running['pid']}, {$running['address']}).");
        return 0;
    }
}
