<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\Http\Adapter;
use Cairo\Http\Request as CairoRequest;
use Cairo\Http\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Throwable;

/**
 * EXPERIMENT: a request served without Octane, in a world of its own
 * (SharedApp without reuse), where the app is as boot left it.
 *
 * With the kernel a request takes Laravel's whole way: the global
 * middleware, the router, terminate(). Without, it goes straight to the
 * router: the route's own middleware runs, the global middleware and the
 * terminating callbacks do not.
 */
final class Resolver
{
    public function __construct(private readonly bool $kernel)
    {
    }

    public function handle(Application $app, CairoRequest $req): Response
    {
        $request = Adapter::toSymfony($req, Request::class);
        if ($this->kernel) {
            $kernel = $app->make(Kernel::class);
            $response = $kernel->handle($request);
            $out = Adapter::fromSymfony($response, $request);
            $kernel->terminate($request, $response);
            return $out;
        }
        $app->instance('request', $request);
        Facade::clearResolvedInstance('request');
        try {
            $response = $app->make('router')->dispatch($request);
        } catch (Throwable $e) {
            $handler = $app->make(ExceptionHandler::class);
            $handler->report($e);
            $response = $handler->render($request, $e);
        }
        return Adapter::fromSymfony($response, $request);
    }
}
