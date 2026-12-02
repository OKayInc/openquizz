<?php

namespace App\Providers;

use App\Models\TriviaEvent;
use App\Models\User;
use App\Policies\TriviaEventPolicy;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Paginator::useBootstrapFive();
        Gate::policy(TriviaEvent::class, TriviaEventPolicy::class);
        Gate::define('access-system', fn (User $user): bool => $user->hasVerifiedEmail() && $user->is_system_owner);
    }
}
