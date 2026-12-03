<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use InvalidArgumentException;

/**
 * How the runtime serves: config/cairo.php, and over it what
 * `php artisan cairo:serve` was told (the CAIRO_LARAVEL_* variables of the
 * server's environment, which reach a cached configuration too).
 */
final class Settings
{
    private const SERVES = ['octane', 'kernel', 'router'];
    private const POOLS = ['request', 'statement', 'off'];

    /** What an option of cairo:serve is called in the configuration, and in the server's environment. */
    public const OPTIONS = [
        'host' => 'CAIRO_LARAVEL_HOST',
        'port' => 'CAIRO_LARAVEL_PORT',
        'threads' => 'CAIRO_LARAVEL_THREADS',
        'in_flight' => 'CAIRO_LARAVEL_IN_FLIGHT',
        'max_requests' => 'CAIRO_LARAVEL_MAX_REQUESTS',
        'serve' => 'CAIRO_LARAVEL_SERVE',
        'pool' => 'CAIRO_LARAVEL_POOL',
        'pool_max' => 'CAIRO_LARAVEL_POOL_MAX',
        'leaks' => 'CAIRO_LARAVEL_LEAKS',
        'warm' => 'CAIRO_LARAVEL_WARM',
    ];

    /**
     * @param int $threads 0: one for each CPU
     * @param int $maxRequests for each request in flight, before the thread is replaced; 0: never
     * @param string $serve octane (Octane's worker in a world that is used again), kernel (a new world for each request) or router
     * @param string $pool request, statement or off
     * @param list<string> $warm paths that each thread requests once before it serves
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly int $threads,
        public readonly int $inFlight,
        public readonly int $maxRequests,
        public readonly string $serve,
        public readonly string $pool,
        public readonly int $poolMax,
        public readonly bool $leaks,
        public readonly array $warm = [],
    ) {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException("cairo.port is {$port}: it takes a port from 1 to 65535.");
        }
        if (!in_array($serve, self::SERVES, true)) {
            throw new InvalidArgumentException("cairo.serve is \"{$serve}\": it takes octane, kernel or router.");
        }
        if (!in_array($pool, self::POOLS, true)) {
            throw new InvalidArgumentException("cairo.pool is \"{$pool}\": it takes request, statement or off.");
        }
        foreach ($warm as $path) {
            if (!is_string($path) || !str_starts_with($path, '/')) {
                throw new InvalidArgumentException('cairo.warm takes paths of the app, each with a leading "/".');
            }
        }
    }

    /**
     * @param array<string, mixed> $config config/cairo.php
     * @param array<string, string> $env the server's environment
     */
    public static function from(array $config, array $env = []): self
    {
        foreach (self::OPTIONS as $key => $variable) {
            if (($env[$variable] ?? '') !== '') {
                $config[$key] = $env[$variable];
            }
        }
        $threads = $config['threads'] ?? 'auto';
        $warm = $config['warm'] ?? [];
        $inFlight = max(1, (int) ($config['in_flight'] ?? 8));
        return new self(
            host: (string) ($config['host'] ?? '127.0.0.1'),
            port: (int) ($config['port'] ?? 8000),
            threads: $threads === 'auto' ? 0 : max(0, (int) $threads),
            inFlight: $inFlight,
            maxRequests: max(0, (int) ($config['max_requests'] ?? 500)),
            serve: (string) ($config['serve'] ?? 'kernel'),
            pool: (string) ($config['pool'] ?? 'request'),
            poolMax: max(1, (int) (($config['pool_max'] ?? null) ?: $inFlight)),
            leaks: filter_var($config['leaks'] ?? false, FILTER_VALIDATE_BOOL),
            warm: array_values(is_string($warm) ? array_filter(explode(',', $warm), 'strlen') : (array) $warm),
        );
    }

    public function address(): string
    {
        return (str_contains($this->host, ':') ? "[{$this->host}]" : $this->host) . ':' . $this->port;
    }
}
