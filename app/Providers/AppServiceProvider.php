<?php

namespace App\Providers;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\Role;
use App\Models\User;
use App\Services\Payments\Gateways\MidtransGateway;
use App\Support\Documentation\SwaggerDocumentTransformer;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, function ($app): PaymentGateway {
            $provider = (string) config('payment.default', 'midtrans');

            return match ($provider) {
                'midtrans' => $app->make(MidtransGateway::class),
                default => throw new InvalidArgumentException("Payment gateway [{$provider}] tidak didukung."),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Admin role implicitly has all permissions (Super Admin gate)
        Gate::before(function ($user, $ability) {
            return $user->hasRole(Role::Admin->value) ? true : null;
        });

        Gate::define('viewPulse', function (?User $user): bool {
            if ($this->app->environment('local')) {
                return true;
            }

            return $user !== null && $user->hasRole(Role::Admin->value);
        });

        // Docs are always available locally. Outside local, opt in explicitly with
        // SCRAMBLE_ENABLED=true when the deployment can expose the API reference.
        Gate::define('viewApiDocs', function (?User $user): bool {
            return $this->app->environment('local')
                || (bool) config('scramble.docs_enabled', false);
        });

        Scramble::configure()->withDocumentTransformers(SwaggerDocumentTransformer::class);

        // Baseline API protection per authenticated user (or IP for guests).
        RateLimiter::for('api', function (Request $request) {
            $key = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(120)->by('api|'.$key);
        });

        // Public QR endpoints: per-table limit prevents restaurant Wi-Fi NAT from starving other tables.
        RateLimiter::for('qr', function (Request $request) {
            $token = (string) ($request->route('token') ?? $request->route('tableCode') ?? 'resolve');

            return [
                Limit::perMinute(30)->by('qr-table|'.$request->ip().'|'.$token),
                Limit::perMinute(300)->by('qr-ip|'.$request->ip()),
            ];
        });

        // Staff login brute-force protection.
        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) $request->input('email', '')).'|'.$request->ip();

            return [
                Limit::perMinute(10)->by($key),
                Limit::perHour(30)->by($key),
            ];
        });

        // PIN login has a tighter limit; the user row also enforces a lockout.
        RateLimiter::for('pin-login', function (Request $request) {
            $key = strtolower((string) $request->input('email', '')).'|'.$request->ip();

            return [
                Limit::perMinute(5)->by($key),
                Limit::perMinute(20)->by('pin|'.$request->ip()),
            ];
        });

        // Password reset emails are expensive and a common abuse target.
        RateLimiter::for('password-reset', function (Request $request) {
            $key = strtolower((string) $request->input('email', '')).'|'.$request->ip();

            return [
                Limit::perMinute(5)->by($key),
                Limit::perMinute(10)->by('password-reset|'.$request->ip()),
            ];
        });

        // Unlock attempts are per authenticated device/user.
        RateLimiter::for('unlock', function (Request $request) {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip();

            return Limit::perMinute(10)->by($key);
        });

        // Payment callbacks may arrive in bursts during retries.
        RateLimiter::for('payment-webhook', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });
    }
}
