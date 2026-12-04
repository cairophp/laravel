<?php

// The package suite's routes: /pk/{package}/{id} uses a package for the user
// {id} and answers {"id": ...} with what the package gave back for that
// user, after a wait that lets the thread's other requests run in between.
// tests/packages/run.php asks many at once and compares each id.

declare(strict_types=1);

use App\Pk\PkData;
use App\Pk\PkExport;
use App\Pk\PkPost;
use App\Pk\PkUser;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Intervention\Image\Laravel\Facades\Image;
use Laravel\Cashier\Cashier;
use Laravel\Passport\Passport;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Facades\Socialite;
use Maatwebsite\Excel\Facades\Excel;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;
use Nwidart\Modules\Facades\Module;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\QueryBuilder\QueryBuilder;
use Yajra\DataTables\Facades\DataTables;

/** @var array<string, Closure(int): mixed> $uses what each package gives back for a user */
$uses = [
    'sanctum' => static function (int $id) {
        $token = PkUser::findOrFail($id)->createToken('pk')->plainTextToken;
        usleep(20_000);
        return PersonalAccessToken::findToken($token)?->tokenable_id;
    },
    'permission' => static function (int $id) {
        $user = PkUser::findOrFail($id);
        $user->syncRoles([Role::findByName($id % 2 === 0 ? 'even' : 'odd')]);
        usleep(20_000);
        return $user->hasRole($id % 2 === 0 ? 'even' : 'odd') && !$user->hasRole($id % 2 === 0 ? 'odd' : 'even') ? $id : 0;
    },
    'livewire' => static function (int $id) {
        $html = Blade::render('<livewire:pk-counter :n="$n" />', ['n' => $id]);
        usleep(20_000);
        return preg_match('/count-(\d+)-end/', $html, $m) === 1 ? (int) $m[1] : 0;
    },
    'inertia' => static function (int $id) {
        $page = Inertia::render('Home', ['id' => $id])->toResponse(request())->getContent();
        usleep(20_000);
        return preg_match('/"props":\{"id":(\d+)/', (string) $page, $m) === 1 ? (int) $m[1] : 0;
    },
    'socialite' => static function (int $id) {
        config(['services.github' => ['client_id' => "client-{$id}", 'client_secret' => 's', 'redirect' => 'http://localhost/cb']]);
        usleep(20_000);
        $url = Socialite::driver('github')->stateless()->redirect()->getTargetUrl();
        return preg_match('/client_id=client-(\d+)/', $url, $m) === 1 ? (int) $m[1] : 0;
    },
    'debugbar' => static function (int $id) {
        debugbar()->info("pk-{$id}");
        usleep(20_000);
        $messages = array_column(debugbar()->getCollector('messages')->getMessages(), 'message');
        $mine = array_values(array_filter($messages, static fn ($m): bool => str_contains((string) $m, 'pk-')));
        return count($mine) === 1 ? (int) substr((string) $mine[0], 3) : 0;
    },
    'pennant' => static function (int $id) {
        $active = Feature::for(PkUser::findOrFail($id))->active('pk-even');
        usleep(20_000);
        return $active === ($id % 2 === 0) ? $id : 0;
    },
    'passport' => static fn (int $id) => Passport::scopeIds() === ['pk-read', 'pk-write'] ? $id : 0,
    'cashier' => static fn (int $id) => (int) preg_replace('/\D/', '', Cashier::formatAmount($id * 100, 'usd')) / 100,
    'scout' => static function (int $id) {
        $found = PkUser::search("User {$id}")->get()->firstWhere('name', "User {$id}");
        usleep(20_000);
        return $found?->id;
    },
    'activitylog' => static function (int $id) {
        activity()->causedBy(PkUser::findOrFail($id))->log($what = 'pk-' . bin2hex(random_bytes(8)));
        usleep(20_000);
        return Activity::where('description', $what)->first()?->causer_id;
    },
    'query-builder' => static function (int $id) {
        request()->merge(['filter' => ['name' => "User {$id}"]]);
        usleep(20_000);
        return QueryBuilder::for(PkUser::class, request())->allowedFilters('name')->get()->firstWhere('name', "User {$id}")?->id;
    },
    'data' => static fn (int $id) => PkData::from(['id' => $id, 'name' => 'x'])->toArray()['id'],
    'translatable' => static function (int $id) {
        $post = (new PkPost())->setTranslation('title', 'en', "t-{$id}")->setTranslation('title', 'fr', "f-{$id}");
        app()->setLocale($id % 2 === 0 ? 'en' : 'fr');
        usleep(20_000);
        return $post->title === ($id % 2 === 0 ? "t-{$id}" : "f-{$id}") ? $id : 0;
    },
    'excel' => static fn (int $id) => strlen(Excel::raw(new PkExport($id), \Maatwebsite\Excel\Excel::XLSX)) > 1000 ? $id : 0,
    'image' => static fn (int $id) => str_starts_with((string) Image::createImage(8, 8)->fill('ff0000')->encodeUsingMediaType('image/png'), "\x89PNG") ? $id : 0,
    'dompdf' => static fn (int $id) => str_starts_with(Pdf::loadHTML("<h1>Doc {$id}</h1>")->output(), '%PDF') ? $id : 0,
    'jwt' => static function (int $id) {
        $token = JWTAuth::fromUser(PkUser::findOrFail($id));
        usleep(20_000);
        return (int) JWTAuth::setToken($token)->getPayload()->get('sub');
    },
    'sentry' => static function (int $id) {
        \Sentry\configureScope(static fn (\Sentry\State\Scope $scope) => $scope->setTag('pk', (string) $id));
        usleep(20_000);
        $tag = null;
        \Sentry\configureScope(static function (\Sentry\State\Scope $scope) use (&$tag): void {
            $event = $scope->applyToEvent(\Sentry\Event::createEvent());
            $tag = $event?->getTags()['pk'] ?? null;
        });
        return (int) $tag;
    },
    'datatables' => static fn (int $id) => DataTables::eloquent(PkUser::where('id', $id))->toJson()->getData(true)['data'][0]['id'] ?? 0,
    'modules' => static fn (int $id) => Module::count() === 0 ? $id : 0,
    's3' => static fn (int $id) => Storage::build(['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'bucket' => "b{$id}"])
        ->getConfig()['bucket'] === "b{$id}" ? $id : 0,
    'predis' => static fn (int $id) => (new Predis\Client(['database' => $id % 16]))->getConnection()->getParameters()->database === $id % 16 ? $id : 0,
    'localization' => static fn (int $id) => in_array('en', LaravelLocalization::getSupportedLanguagesKeys(), true) ? $id : 0,
    // The request's own state, as the driver's tests ask it of a bare app.
    'mixed' => static function (int $id) {
        auth()->setUser(PkUser::findOrFail($id));
        config(['app.name' => "app-{$id}"]);
        usleep(50_000);
        return auth()->id() === $id && config('app.name') === "app-{$id}" && (int) request()->route('id') === $id ? $id : 0;
    },
];

Route::get('/pk', static fn () => array_keys($uses));
// How many requests to the routes below Telescope has recorded: run.php requires each one, once.
Route::get('/pk-recorded', static fn () => [
    'requests' => Laravel\Telescope\Storage\EntryModel::where('type', 'request')->where('content->uri', 'like', '/pk/%/%')->count(),
]);
foreach ($uses as $name => $use) {
    Route::get("/pk/{$name}/{id}", static fn (int $id) => ['id' => $use($id)])->whereNumber('id');
}
