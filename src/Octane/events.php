<?php

// Laravel Octane's request events, for an app that has no laravel/octane:
// Runtime::boot() loads this file only when Octane's own classes are not
// there. Packages listen to these names to follow the requests of an app
// that lives on, and the runtime fires them (Runtime::answer()).
//
// Copied from laravel/octane (src/Events, src/Contracts), MIT: see NOTICE.

declare(strict_types=1);

namespace Laravel\Octane\Contracts {
    use Illuminate\Foundation\Application;

    interface OperationTerminated
    {
        public function app(): Application;

        public function sandbox(): Application;
    }
}

namespace Laravel\Octane\Events {
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request;
    use Laravel\Octane\Contracts\OperationTerminated;
    use Symfony\Component\HttpFoundation\Response;

    class RequestReceived
    {
        public function __construct(
            public Application $app,
            public Application $sandbox,
            public Request $request
        ) {
        }
    }

    class RequestHandled
    {
        public function __construct(
            public Application $sandbox,
            public Request $request,
            public Response $response
        ) {
        }
    }

    class RequestTerminated implements OperationTerminated
    {
        public function __construct(
            public Application $app,
            public Application $sandbox,
            public Request $request,
            public Response $response
        ) {
        }

        public function app(): Application
        {
            return $this->app;
        }

        public function sandbox(): Application
        {
            return $this->sandbox;
        }
    }
}
