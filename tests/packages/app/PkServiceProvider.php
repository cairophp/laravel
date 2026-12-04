<?php

declare(strict_types=1);

namespace App\Pk;

use Illuminate\Support\ServiceProvider;
use Laravel\Folio\Folio;
use Laravel\Fortify\Fortify;
use Laravel\Passport\Passport;
use Laravel\Pennant\Feature;
use Livewire\Livewire;

/** What the packages under test are told at boot, as an app tells them. */
final class PkServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Livewire::component('pk-counter', PkCounter::class);
        Feature::define('pk-even', static fn (PkUser $user): bool => $user->id % 2 === 0);
        Passport::tokensCan(['pk-read' => 'Read', 'pk-write' => 'Write']);
        Fortify::loginView(static fn () => response('pk-login-form'));
        Folio::path(resource_path('views/pages'));
        $this->loadRoutesFrom(__DIR__ . '/routes.php');
    }
}
