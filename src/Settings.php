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
    private const POOLS = ['request', 'statement', 'off'];

    /** What an option of cairo:serve is called in the configuration, and in the server's environment. */
    public const OPTIONS = [
        'host' => 'CAIRO_LARAVEL_HOST',
        'port' => 'CAIRO_LARAVEL_PORT',
        'threads' => 'CAIRO_LARAVEL_THREADS',
        'in_flight' => 'CAIRO_LARAVEL_IN_FLIGHT',
        'max_requests' => 'CAIRO_LARAVEL_MAX_REQUESTS',
        'timeout' => 'CAIRO_LARAVEL_TIMEOUT',
        'pool' => 'CAIRO_LARAVEL_POOL',
        'pool_max' => 'CAIRO_LARAVEL_POOL_MAX',
        'leaks' => 'CAIRO_LARAVEL_LEAKS',
        'warm' => 'CAIRO_LARAVEL_WARM',
        'warm_framework' => 'CAIRO_LARAVEL_WARM_FRAMEWORK',
        'stop_when_client_leaves' => 'CAIRO_LARAVEL_STOP_WHEN_CLIENT_LEAVES',
        'max_queue_wait' => 'CAIRO_LARAVEL_MAX_QUEUE_WAIT',
    ];

    /**
     * @param int $threads 0: one for each CPU
     * @param int $maxRequests for each request in flight, before the thread is replaced; 0: never
     * @param string $pool request, statement or off
     * @param list<string> $warm paths that each thread requests once before it serves
     * @param float $timeout the seconds a request may take
     * @param bool $stopWhenClientLeaves a request ends at its next wait once its client is gone
     * @param float $maxQueueWait the seconds a request may wait for its turn before it is refused; 0: no limit
     * @param bool $warmFramework each thread also requests a page the app does not have, once, before it serves
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly int $threads,
        public readonly int $inFlight,
        public readonly int $maxRequests,
        public readonly string $pool,
        public readonly int $poolMax,
        public readonly bool $leaks,
        public readonly array $warm = [],
        public readonly float $timeout = 30.0,
        public readonly bool $stopWhenClientLeaves = false,
        public readonly float $maxQueueWait = 0.0,
        public readonly bool $warmFramework = true,
    ) {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException("cairo.port is {$port}: it takes a port from 1 to 65535.");
        }
        if (!in_array($pool, self::POOLS, true)) {
            throw new InvalidArgumentException("cairo.pool is \"{$pool}\": it takes request, statement or off.");
        }
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException("cairo.timeout is {$timeout}: it takes the seconds a request may take, more than 0.");
        }
        if (!is_finite($maxQueueWait) || $maxQueueWait < 0) {
            throw new InvalidArgumentException("cairo.max_queue_wait is {$maxQueueWait}: it takes the seconds a request may wait for its turn, or 0 for no limit.");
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
            pool: (string) ($config['pool'] ?? 'request'),
            // Twice the requests: each may keep a connection, and their tasks need some that no request has.
            poolMax: max(1, (int) (($config['pool_max'] ?? null) ?: 2 * $inFlight)),
            leaks: filter_var($config['leaks'] ?? false, FILTER_VALIDATE_BOOL),
            warm: array_values(is_string($warm) ? array_filter(explode(',', $warm), 'strlen') : (array) $warm),
            timeout: (float) ($config['timeout'] ?? 30),
            stopWhenClientLeaves: filter_var($config['stop_when_client_leaves'] ?? false, FILTER_VALIDATE_BOOL),
            maxQueueWait: (float) ($config['max_queue_wait'] ?? 0),
            warmFramework: filter_var($config['warm_framework'] ?? true, FILTER_VALIDATE_BOOL),
        );
    }

    public function address(): string
    {
        return (str_contains($this->host, ':') ? "[{$this->host}]" : $this->host) . ':' . $this->port;
    }
}
