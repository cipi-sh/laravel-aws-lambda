<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The limiters count in the default cache store (Valkey), which the
        // server and every Lambda instance share: one budget per visitor,
        // wherever the request lands.
        RateLimiter::for('mail', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('lab', fn (Request $request) => Limit::perMinute(6)->by($request->ip()));
    }
}
