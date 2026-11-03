<?php

use App\Http\Controllers\Api\Auth\ChangePasswordController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\MeController;
use App\Http\Controllers\Api\Auth\PinLoginController;
use App\Http\Controllers\Api\Auth\ResetPasswordController;
use App\Http\Controllers\Api\Auth\UnlockController;
use App\Http\Controllers\Api\DiningTableController;
use App\Http\Controllers\Api\OutletController;
use App\Http\Controllers\Api\SensitiveActionController;
use App\Http\Resources\UserResource;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ApiResponse::success(
    ['app' => config('app.name'), 'timezone' => config('app.timezone'), 'locale' => config('app.locale')],
    'JaMeja API is running'
));

Route::prefix('auth')->group(function () {
    Route::post('login', LoginController::class)->middleware('throttle:login');
    Route::post('login-pin', PinLoginController::class)->middleware('throttle:pin-login');
    Route::post('forgot-password', ForgotPasswordController::class)->middleware('throttle:password-reset');
    Route::post('reset-password', ResetPasswordController::class)->middleware('throttle:password-reset');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', MeController::class);
        Route::post('logout', LogoutController::class);
        Route::post('unlock', UnlockController::class)->middleware('throttle:unlock');

        Route::middleware('session.unlocked')->group(function () {
            Route::post('change-password', ChangePasswordController::class);

            Route::middleware('password.changed')->group(function () {
                Route::put('outlet', [OutletController::class, 'select']);
            });
        });
    });
});

Route::middleware(['auth:sanctum', 'session.unlocked', 'password.changed'])->group(function () {
    Route::get('/outlets', [OutletController::class, 'index']);

    // Domain endpoints scoped to an outlet:
    Route::middleware('outlet.selected')->group(function () {
        // Table actions ([05.17])
        Route::post('/tables/{table}/close', [DiningTableController::class, 'close']);

        // Sensitive actions & audit ([05.16], [05.17])
        Route::post('/actions/void', [SensitiveActionController::class, 'void']);
        Route::post('/actions/discount', [SensitiveActionController::class, 'discount']);
        Route::get('/audit/sensitive-actions', [SensitiveActionController::class, 'auditLog']);
    });
});

Route::get('/user', fn (Request $request) => ApiResponse::success(
    new UserResource($request->user()?->loadMissing('outlet')),
    'User saat ini.'
))->middleware(['auth:sanctum', 'session.unlocked']);
