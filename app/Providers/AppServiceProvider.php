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
        // Public QR endpoints: scanned by anyone, must be abuse-resistant.
        RateLimiter::for('qr', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Staff login brute-force protection.
        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) $request->input('email', '')).'|'.$request->ip();

            return Limit::perMinute(10)->by($key);
        });
    }
}
