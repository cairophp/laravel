<?php

// What a request can leave behind in an app that lives on, one probe for each
// place where code keeps state: /cairo-test/dirty sets them all, and
// /cairo-test/probe, a later request, says which of them it still finds.

use Carbon\Carbon;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Number;

if (!class_exists('CairoTestTenant')) {
    /** As a package keeps "the current tenant": a static, and a singleton's property. */
    final class CairoTestTenant
    {
        public static ?string $current = null;
        public ?string $name = null;
        public int $count = 0;
        /** @var list<string> */
        public array $log = [];
    }

    function cairo_test_memo(?string $set = null): ?string
    {
        static $memo = null;
        return $memo = $set ?? $memo;
    }
}
app()->singleton(CairoTestTenant::class);
app()->singleton('cairo-test.lazy', fn () => new CairoTestTenant());
app()->instance('cairo-test.booted', new CairoTestTenant());   // as a provider's boot() makes a service

Route::get('/cairo-test/dirty', function () {
    // The app's own classes and services.
    CairoTestTenant::$current = 'dirty';
    app(CairoTestTenant::class)->name = 'dirty';
    app(CairoTestTenant::class)->log[] = 'dirty';
    app('cairo-test.lazy')->name = 'dirty';   // made by this request
    app('cairo-test.booted')->name = 'dirty';
    app()->instance('cairo-test.bound', 'dirty');
    app()->bind('cairo-test.rebound', fn () => 'dirty');
    // The framework's services.
    auth()->setUser(new GenericUser(['id' => 9]));
    config(['cairo-test.key' => 'dirty']);
    App::setLocale('fr');
    URL::forceScheme('https');
    URL::defaults(['tenant' => 'dirty']);
    View::share('cairo-test', 'dirty');
    Event::listen('cairo-test.event', fn () => 'dirty');
    Gate::define('cairo-test-ability', fn () => true);
    DB::connection()->enableQueryLog();
    DB::beginTransaction();   // never ended
    // The framework's statics.
    Model::unguard();
    Model::preventLazyLoading();
    Carbon::setTestNow('2001-01-01 00:00:00');
    Collection::macro('cairoTestDirty', fn () => 'dirty');
    Number::useLocale('de');
    // What is the thread's under PHP itself.
    cairo_test_memo('dirty');
    $GLOBALS['cairo_test_global'] = 'dirty';
    date_default_timezone_set('Asia/Tokyo');
    ini_set('precision', '5');
    error_reporting(0);
    putenv('CAIRO_TEST_ENV=dirty');
    return ['dirty' => true];
});

Route::get('/cairo-test/probe', fn () => array_keys(array_filter([
    'a static property of an app class' => CairoTestTenant::$current !== null,
    'a property of a singleton' => app(CairoTestTenant::class)->name !== null,
    'an array in a singleton' => app(CairoTestTenant::class)->log !== [],
    'a property of a service that boot made' => app('cairo-test.booted')->name !== null,
    'a singleton the request made' => app('cairo-test.lazy')->name !== null,
    'an instance the request bound' => app()->bound('cairo-test.bound'),
    'a binding the request added' => app()->bound('cairo-test.rebound'),
    'the signed-in user' => auth()->id() !== null,
    'a config value' => config('cairo-test.key') !== null,
    'the locale' => App::getLocale() !== 'en',
    'the forced URL scheme' => str_starts_with(url('/x'), 'https:'),
    'URL defaults' => URL::getDefaultParameters() !== [],
    'data shared with the views' => View::shared('cairo-test') !== null,
    'an event listener' => Event::hasListeners('cairo-test.event'),
    'a Gate ability' => Gate::has('cairo-test-ability'),
    'the query log switch' => DB::connection()->logging(),
    'an open database transaction' => DB::transactionLevel() > 0,
    'Model::unguard()' => Model::isUnguarded(),
    'Model::preventLazyLoading()' => Model::preventsLazyLoading(),
    "Carbon's test time" => Carbon::hasTestNow(),
    'a macro' => Collection::hasMacro('cairoTestDirty'),
    "Number's locale" => Number::defaultLocale() !== 'en',
    'a static variable of a function' => cairo_test_memo() !== null,
    'a global variable' => isset($GLOBALS['cairo_test_global']),
    'the time zone (date_default_timezone_set)' => date_default_timezone_get() === 'Asia/Tokyo',
    'an ini setting (ini_set)' => ini_get('precision') === '5',
    'error_reporting()' => error_reporting() === 0,
    'an environment variable (putenv)' => getenv('CAIRO_TEST_ENV') !== false,
])));

// The warm boot. What the thread did before its requests, each request finds done:
Route::get('/cairo-test/warmed', fn () => [
    'models' => array_keys((new ReflectionProperty(Model::class, 'booted'))->getValue()),
    'inflector' => (new ReflectionProperty(Illuminate\Support\Pluralizer::class, 'inflector'))->getValue() !== null,
    'connections' => array_keys(DB::getConnections()),
    // What Eloquent keeps of a model's class, before this request asked a model anything,
    'mutators' => array_keys((new ReflectionProperty(Model::class, 'mutatorCache'))->getValue()),
    'casts' => array_keys((new ReflectionProperty(Model::class, 'castTypeCache'))->getValue()),
    // and of the routes, one that this request is not on: its pattern and its middleware.
    'route' => (static fn (Illuminate\Routing\Route $route): array => [
        'compiled' => $route->getCompiled() !== null,
        'middleware' => $route->computedMiddleware,
    ])(Route::getRoutes()->get('GET')['cairo-test/counted']),
]);
// and what a warm request left in the app is where every request starts, not what the last one left.
Route::get('/cairo-test/counted', fn () => ['count' => ++app('cairo-test.booted')->count]);
Route::get('/cairo-test/fails', fn () => throw new RuntimeException('this page fails'));
// A warm request's visitor is nobody else's: a new visitor starts a session of its own, with a
// CSRF token of its own, and gets none of the cookies a warm request queued nor the nonce of its
// page (Warm::forgetTheVisitor()).
Route::get('/cairo-test/visitor', function () {
    $seen = ['token' => csrf_token(), 'warm' => session('cairo-test.warm'), 'queued' => Cookie::hasQueued('cairo-test-warm'),
        'nonce' => Illuminate\Support\Facades\Vite::cspNonce()];
    if (request()->hasHeader('X-Cairo-Warm')) {
        session(['cairo-test.warm' => true]);
        Cookie::queue('cairo-test-warm', 'yes');
        Illuminate\Support\Facades\Vite::useCspNonce('warm');
    }
    return $seen;
});
// The framework's services that a warm request made stay for every request (Warm::KEPT):
// no request builds them again, and each request has its own values in them. A singleton of
// the app's that a warm request made is not kept, nor one of the framework's that is not on
// that list (Vite keeps the assets of a page): each request makes its own, or has boot's.
$GLOBALS['cairo_test_built'] = [];
$cairoTestServices = ['redirect', Illuminate\Contracts\Debug\ExceptionHandler::class, Illuminate\Foundation\Vite::class, 'cairo-test.lazy'];
foreach ($cairoTestServices as $service) {
    app()->afterResolving($service, static function () use ($service): void {
        $GLOBALS['cairo_test_built'][$service] = ($GLOBALS['cairo_test_built'][$service] ?? 0) + 1;
    });
}
app()->booted(static fn () => $GLOBALS['cairo_test_vite_by_boot'] = app()->resolved(Illuminate\Foundation\Vite::class));
Route::get('/cairo-test/kept/{mark}', function (string $mark) {
    $handler = app(Illuminate\Contracts\Debug\ExceptionHandler::class);
    redirect();
    app(Illuminate\Foundation\Vite::class);
    app('cairo-test.lazy');
    $dontReport = (new ReflectionProperty($handler, 'dontReport'))->getValue($handler);
    $handler->ignore($mark);
    $built = $GLOBALS['cairo_test_built'];
    ksort($built);
    return ['built' => $built, 'dontReport' => $dontReport, 'viteByBoot' => $GLOBALS['cairo_test_vite_by_boot']];
});
// The requests a thread answered before it served, as the app saw them: each with its mark.
Event::listen(Illuminate\Foundation\Http\Events\RequestHandled::class, static function ($handled): void {
    app('cairo-test.booted')->log[] = $handled->request->getPathInfo() . ' ' . $handled->request->headers->get('X-Cairo-Warm') . ' ' . $handled->response->getStatusCode();
});
Route::get('/cairo-test/warm-requests', fn () => app('cairo-test.booted')->log);
if (getenv('CAIRO_TEST_FALLBACK')) {
    Route::fallback(fn () => response('the app has a page for every path', 404));
}
