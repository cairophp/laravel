<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Process\Process;

/**
 * What `cairo:serve` writes down of the server it started, for `cairo:reload`,
 * `cairo:stop` and `cairo:status`: a file in the app's storage.
 */
final class ServerState
{
    public function __construct(private readonly string $path)
    {
    }

    public static function of(Application $laravel): self
    {
        return new self($laravel->storagePath('logs/cairo-server-state.json'));
    }

    public function write(int $pid, string $address): void
    {
        file_put_contents($this->path, json_encode(['pid' => $pid, 'address' => $address], JSON_PRETTY_PRINT) . "\n", LOCK_EX);
    }

    public function forget(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /** @return array{pid: int, address: string}|null none: no server was written down, or its process is gone */
    public function running(): ?array
    {
        $state = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        if (!is_array($state) || !is_int($state['pid'] ?? null) || $state['pid'] < 1 || !is_dir("/proc/{$state['pid']}")) {
            return null;
        }
        return ['pid' => $state['pid'], 'address' => (string) ($state['address'] ?? '')];
    }

    /** Sends the server a signal by name (TERM, USR1). False when there is none to send it to. */
    public function signal(string $name): bool
    {
        $state = $this->running();
        if ($state === null) {
            return false;
        }
        return (new Process(['kill', "-{$name}", (string) $state['pid']]))->run() === 0;
    }
}
