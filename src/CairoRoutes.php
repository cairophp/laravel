<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\Http\Server;
use Illuminate\Foundation\Application;

/**
 * The app's routes/cairo.php: routes declared on Cairo's HTTP server ($http)
 * beside Laravel's, which Cairo answers before Laravel's fallback. A route
 * that Go or Rust answers (new GoRoute(...), new RustRoute(...)) runs no PHP;
 * a PHP handler there is Cairo's own (Request, Context) and runs outside
 * Laravel. Neither reaches Laravel's middleware, sessions or authentication,
 * and a Laravel route with the same method and path is never reached: that is
 * logged as the thread boots.
 */
final class CairoRoutes
{
    public static function load(Server $http, Application $laravel): void
    {
        $file = $laravel->basePath('routes/cairo.php');
        if (!is_file($file)) {
            return;
        }
        $before = count($http->spec()['routes']);
        (static function (Server $http) use ($file): void {
            require $file;
        })($http);
        $laravelRoutes = null;
        foreach (array_slice($http->spec()['routes'], $before) as $route) {
            $laravelRoutes ??= self::laravelRoutes($laravel);
            if (isset($laravelRoutes[$route['method'] . ' ' . self::shape($route['path'])])) {
                error_log("cairo: {$route['method']} {$route['path']} is answered by routes/cairo.php" . self::by($route)
                    . ': the Laravel route of the same path, with its middleware and authentication, is never reached');
            }
        }
    }

    /** @param array<string, mixed> $route */
    private static function by(array $route): string
    {
        return match (true) {
            isset($route['go']) => " in Go ({$route['go']})",
            isset($route['rust']) => " in Rust ({$route['rust']})",
            default => ' in PHP',
        };
    }

    /**
     * Laravel's routes by method and the shape of their path.
     *
     * @return array<string, true>
     */
    private static function laravelRoutes(Application $laravel): array
    {
        $shapes = [];
        foreach ($laravel->make('router')->getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $shapes[$method . ' ' . self::shape($route->uri())] = true;
            }
        }
        return $shapes;
    }

    /** A path with its parameters unnamed, as Laravel and Go both match it: /chirps/{} for /chirps/{chirp}. */
    private static function shape(string $path): string
    {
        return '/' . trim((string) preg_replace('/\{[^}]*\}/', '{}', $path), '/');
    }
}
