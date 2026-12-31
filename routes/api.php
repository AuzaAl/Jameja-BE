<?php

use App\Http\Controllers\Api\AreaController;
use App\Http\Controllers\Api\Auth\ChangePasswordController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\MeController;
use App\Http\Controllers\Api\Auth\PinLoginController;
use App\Http\Controllers\Api\Auth\ResetPasswordController;
use App\Http\Controllers\Api\Auth\UnlockController;
use App\Http\Controllers\Api\Auth\VerifyPinController;
use App\Http\Controllers\Api\BillSplitController;
use App\Http\Controllers\Api\DiningTableController;
use App\Http\Controllers\Api\DiningTableQrController;
use App\Http\Controllers\Api\MenuCategoryController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OperationalAlertController;
use App\Http\Controllers\Api\OperationalSettingController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderReceiptEmailController;
use App\Http\Controllers\Api\OutletConfigController;
use App\Http\Controllers\Api\OutletController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\PrintController;
use App\Http\Controllers\Api\PromoBannerController;
use App\Http\Controllers\Api\QrMenuController;
use App\Http\Controllers\Api\QrNotificationController;
use App\Http\Controllers\Api\QrOrderController;
use App\Http\Controllers\Api\QrPaymentController;
use App\Http\Controllers\Api\QrResolveController;
use App\Http\Controllers\Api\QrServiceRequestController;
use App\Http\Controllers\Api\QrSessionController;
use App\Http\Controllers\Api\QrVoucherController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RolePermissionController;
use App\Http\Controllers\Api\SensitiveActionController;
use App\Http\Controllers\Api\ServiceRequestController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\StaffUserController;
use App\Http\Controllers\Api\StationController;
use App\Http\Controllers\Api\TableGroupController;
use App\Http\Controllers\Api\TableSessionController;
use App\Http\Controllers\Api\VoucherController;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Throwable;

Route::get('/health', function () {
    $checks = ['database' => 'ok'];
    $healthy = true;

    try {
        DB::select('SELECT 1');
    } catch (Throwable) {
        $checks['database'] = 'failed';
        $healthy = false;
    }

    if (config('cache.default') === 'redis' || config('queue.default') === 'redis') {
        try {
            Redis::connection()->ping();
            $checks['redis'] = 'ok';
        } catch (Throwable) {
            $checks['redis'] = 'failed';
            $healthy = false;
        }
    }

    $payload = [
        'app' => config('app.name'),
        'timezone' => config('app.timezone'),
        'locale' => config('app.locale'),
        'checks' => $checks,
    ];

    if (! $healthy) {
        return ApiResponse::error('JaMeja API tidak sehat.', 503, null, $payload, 'service_unavailable');
    }

    return ApiResponse::success($payload, 'JaMeja API is running');
});

// Gateway callback is public but authenticity is verified from the signature ([10.3]).
Route::post('/webhooks/payment', PaymentWebhookController::class)
    ->middleware('throttle:payment-webhook');

// Public QR entry: standard semantic resolver (/m/{outlet}/{table}), menu, session, voucher, notifications, and QRIS.
Route::get('/qr/resolve/{outletSlug}/{tableCode}', [QrResolveController::class, 'resolve'])
    ->middleware('throttle:qr');
Route::get('/qr/token/{token}/resolve', [QrResolveController::class, 'resolveToken'])
    ->middleware('throttle:qr');
Route::get('/qr/{token}/menu', [QrMenuController::class, 'index'])
    ->middleware('throttle:qr');
Route::get('/qr/{token}/session', [QrSessionController::class, 'show'])
    ->middleware('throttle:qr');
Route::post('/qr/{token}/session', [QrSessionController::class, 'store'])
    ->middleware('throttle:qr');
Route::get('/qr/{token}/notifications', [QrNotificationController::class, 'index'])
    ->middleware('throttle:qr');
Route::post('/qr/{token}/vouchers/validate', [QrVoucherController::class, 'validateCode'])
    ->middleware('throttle:qr');
Route::post('/qr/{token}/orders/voucher', [QrVoucherController::class, 'applyToSession'])
    ->middleware('throttle:qr');
Route::delete('/qr/{token}/orders/voucher', [QrVoucherController::class, 'removeFromSession'])
    ->middleware('throttle:qr');
Route::post('/qr/{token}/receipt/email', [OrderReceiptEmailController::class, 'sendForQr'])
    ->middleware('throttle:qr');
Route::post('/qr/{token}/payments/qris', [QrPaymentController::class, 'store'])
    ->middleware(['throttle:qr', 'idempotency:required']);
Route::get('/qr/{token}/payments/{payment}', [QrPaymentController::class, 'show'])
    ->whereNumber('payment')
    ->middleware('throttle:qr');

// Public QR ordering into the same table bill ([08.1], [08.2]).
Route::post('/qr/{token}/orders', [QrOrderController::class, 'store'])
    ->middleware(['throttle:qr', 'idempotency:required']);
Route::post('/qr/{token}/orders/items', [QrOrderController::class, 'addItems'])
    ->middleware(['throttle:qr', 'idempotency:required']);

// Public QR service requests: call waiter, request bill, and cancel pending call ([11.15], [11.16]).
Route::post('/qr/{token}/call-waiter', [QrServiceRequestController::class, 'callWaiter'])
    ->middleware('throttle:qr');
Route::post('/qr/{token}/request-bill', [QrServiceRequestController::class, 'requestBill'])
    ->middleware('throttle:qr');
Route::delete('/qr/{token}/service-requests/{serviceRequest}', [QrServiceRequestController::class, 'cancel'])
    ->whereNumber('serviceRequest')
    ->middleware('throttle:qr');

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
                Route::post('verify-pin', VerifyPinController::class)->middleware(['outlet.selected', 'throttle:unlock']);
            });
        });
    });
});

Route::middleware(['auth:sanctum', 'session.unlocked', 'password.changed'])->group(function () {
    Route::get('/outlets', [OutletController::class, 'index']);
    Route::put('/outlets/{outlet}', [OutletController::class, 'update'])
        ->middleware('can:outlets.manage');

    // Menu catalog is global across outlets ([06.1], [06.2], [06.3]).
    Route::middleware('can:menu.view')->group(function () {
        Route::get('/menu-categories', [MenuCategoryController::class, 'index']);
        Route::get('/menu-categories/{category}', [MenuCategoryController::class, 'show']);
        Route::get('/menus', [MenuController::class, 'index']);
        Route::get('/menus/{menu}', [MenuController::class, 'show']);
        Route::get('/stations', [StationController::class, 'index']);
        Route::get('/stations/{station}', [StationController::class, 'show']);
    });

    Route::middleware('can:menu.manage')->group(function () {
        Route::post('/menu-categories', [MenuCategoryController::class, 'store']);
        Route::match(['put', 'patch'], '/menu-categories/{category}', [MenuCategoryController::class, 'update']);
        Route::delete('/menu-categories/{category}', [MenuCategoryController::class, 'destroy']);

        Route::post('/menus', [MenuController::class, 'store']);
        Route::match(['put', 'patch'], '/menus/{menu}', [MenuController::class, 'update']);
        Route::delete('/menus/{menu}', [MenuController::class, 'destroy']);

        Route::put('/stations/{station}', [StationController::class, 'update']);

        Route::post('/menus/{menu}/photo', [MenuController::class, 'storePhoto']);
        Route::delete('/menus/{menu}/photo', [MenuController::class, 'destroyPhoto']);
    });

    Route::patch('/menus/{menu}/availability', [MenuController::class, 'updateAvailability'])
        ->middleware('can:menu.availability');

    // Domain endpoints scoped to an outlet:
    Route::middleware('outlet.selected')->group(function () {
        // Read-only outlet operational config for all authenticated staff (POS/Waiter/KDS/Admin)
        Route::get('/outlet/config', [OutletConfigController::class, 'show']);

        // Promo banners & voucher CMS + POS voucher validation/application
        Route::get('/promos', [PromoBannerController::class, 'index'])
            ->middleware('can:menu.view');
        Route::get('/vouchers', [VoucherController::class, 'index'])
            ->middleware('can:menu.view');
        Route::post('/vouchers/validate', [VoucherController::class, 'validateCode'])
            ->middleware('can:orders.view');
        Route::post('/orders/{order}/voucher', [VoucherController::class, 'applyToOrder'])
            ->middleware('can:orders.edit');
        Route::delete('/orders/{order}/voucher', [VoucherController::class, 'removeFromOrder'])
            ->middleware('can:orders.edit');
        Route::post('/orders/{order}/email-receipt', [OrderReceiptEmailController::class, 'sendForStaff'])
            ->middleware('can:orders.view');

        Route::middleware('can:menu.manage')->group(function () {
            Route::post('/promos', [PromoBannerController::class, 'store']);
            Route::match(['put', 'patch'], '/promos/{promoBanner}', [PromoBannerController::class, 'update']);
            Route::post('/promos/{promoBanner}/image', [PromoBannerController::class, 'uploadImage']);
            Route::delete('/promos/{promoBanner}', [PromoBannerController::class, 'destroy']);

            Route::post('/vouchers', [VoucherController::class, 'store']);
            Route::match(['put', 'patch'], '/vouchers/{voucher}', [VoucherController::class, 'update']);
            Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy']);
        });

        // Areas & tables ([06.6])
        Route::middleware('can:tables.view')->group(function () {
            Route::get('/areas', [AreaController::class, 'index']);
            Route::get('/areas/{area}', [AreaController::class, 'show']);
            Route::get('/tables', [DiningTableController::class, 'index']);
            Route::get('/tables/{table}', [DiningTableController::class, 'show']);

            // Ringkasan sesi meja ([07.6])
            Route::get('/tables/{table}/summary', [TableSessionController::class, 'summary']);
        });

        // Kotak masuk layanan meja: panggilan pelayan dan permintaan bill ([11.15], [11.16]).
        Route::get('/service-requests', [ServiceRequestController::class, 'index'])
            ->middleware('can:tables.view');
        Route::patch('/service-requests/{serviceRequest}', [ServiceRequestController::class, 'update'])
            ->middleware('can:tables.view');
        Route::get('/cashier/inbox', [ServiceRequestController::class, 'cashierInbox'])
            ->middleware('can:payments.process');
        Route::get('/operational-alerts', [OperationalAlertController::class, 'index'])
            ->middleware('can:tables.view');

        // Table session lifecycle ([07.1]-[07.4])
        Route::post('/tables/{table}/open', [TableSessionController::class, 'open'])
            ->middleware('can:orders.create');
        Route::post('/tables/{table}/move', [TableSessionController::class, 'move'])
            ->middleware('can:orders.edit');
        Route::put('/tables/{table}/status', [TableSessionController::class, 'updateStatus'])
            ->middleware('can:orders.edit');

        // Table groups (Gabung Meja)
        Route::middleware('can:tables.view')->group(function () {
            Route::get('/table-groups', [TableGroupController::class, 'index']);
            Route::get('/table-groups/{tableGroup}', [TableGroupController::class, 'show']);
        });
        Route::post('/table-groups', [TableGroupController::class, 'store'])
            ->middleware('can:orders.create');
        Route::post('/table-groups/{tableGroup}/tables', [TableGroupController::class, 'addTable'])
            ->middleware('can:orders.create');
        Route::delete('/table-groups/{tableGroup}/tables/{table}', [TableGroupController::class, 'removeTable'])
            ->middleware('can:orders.create');
        Route::post('/table-groups/{tableGroup}/dissolve', [TableGroupController::class, 'dissolve'])
            ->middleware('can:orders.create');

        // Order lifecycle ([08.1]-[08.9])
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{order}', [OrderController::class, 'show']);
        Route::post('/orders', [OrderController::class, 'store'])
            ->middleware(['can:orders.create', 'idempotency:required']);
        Route::post('/orders/{order}/items', [OrderController::class, 'addItems'])
            ->middleware(['can:orders.edit', 'idempotency:required']);

        // Dynamic QRIS payment ([10.2]-[10.5])
        Route::get('/orders/{order}/payments', [PaymentController::class, 'index'])
            ->middleware('can:orders.view');
        Route::post('/orders/{order}/payments/qris', [PaymentController::class, 'createQris'])
            ->middleware(['can:payments.process', 'idempotency:required']);
        Route::post('/orders/{order}/payments/manual', [PaymentController::class, 'recordManual'])
            ->middleware(['can:payments.process', 'idempotency:required']);
        Route::post('/orders/{order}/payments/refund', [PaymentController::class, 'refund'])
            ->middleware(['can:payments.refund', 'idempotency:required']);

        // Shift kasir & rekonsiliasi kas ([11.12], [11.13]).
        Route::post('/shifts/open', [ShiftController::class, 'open'])
            ->middleware('can:payments.process');
        Route::post('/shifts/{shift}/close', [ShiftController::class, 'close'])
            ->middleware('can:payments.process');
        Route::get('/shifts/active', [ShiftController::class, 'active'])
            ->middleware('can:payments.process');

        Route::middleware('can:reports.view')->group(function () {
            Route::get('/shifts', [ShiftController::class, 'index']);
            Route::get('/shifts/{shift}', [ShiftController::class, 'show']);
            Route::get('/shifts/{shift}/report', [ShiftController::class, 'report']);
            Route::get('/reports/shifts/{shift}', [ShiftController::class, 'report']);

            // Laporan penjualan, menu, kategori, dan metode pembayaran ([12.11]-[12.13]).
            Route::get('/reports/sales', [ReportController::class, 'sales']);
            Route::get('/reports/menus', [ReportController::class, 'menus']);
            Route::get('/reports/categories', [ReportController::class, 'categories']);
            Route::get('/reports/payment-methods', [ReportController::class, 'paymentMethods']);
        });

        // Split bill per item/per orang dan pembayaran sebagian ([11.6], [11.8]).
        Route::get('/orders/{order}/bill-splits', [BillSplitController::class, 'index'])
            ->middleware('can:orders.view');
        Route::post('/orders/{order}/bill-splits', [BillSplitController::class, 'store'])
            ->middleware(['can:payments.process', 'idempotency:required']);
        Route::delete('/orders/{order}/bill-splits', [BillSplitController::class, 'destroy'])
            ->middleware(['can:payments.process', 'idempotency:required']);

        // Operational tax, service charge, and rounding settings ([10.11]).
        Route::middleware('can:outlets.manage')->group(function () {
            Route::get('/settings/operational', [OperationalSettingController::class, 'show']);
            Route::put('/settings/operational', [OperationalSettingController::class, 'update']);
            Route::get('/settings/gateway', [OutletConfigController::class, 'gateway']);
            Route::post('/settings/gateway/test-webhook', [OutletConfigController::class, 'testWebhook']);
            Route::get('/system/health-summary', [OutletConfigController::class, 'systemHealth']);
            Route::post('/printing/test', [PrintController::class, 'testAgent']);

            Route::put('/roles/matrix', [RolePermissionController::class, 'update']);
            Route::post('/roles/matrix/reset', [RolePermissionController::class, 'reset']);
        });

        // Thermal Print Agent & Receipt/KOT reprint hooks (safe when PRINT_AGENT_ENABLED=false)
        Route::post('/orders/{order}/print-receipt', [PrintController::class, 'printReceipt'])
            ->middleware('can:orders.view');
        Route::post('/orders/{order}/print-ticket', [PrintController::class, 'printTicket'])
            ->middleware('can:orders.view');

        Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus']);
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])
            ->middleware('can:orders.cancel');

        Route::middleware('can:tables.manage')->group(function () {
            Route::post('/areas', [AreaController::class, 'store']);
            Route::match(['put', 'patch'], '/areas/{area}', [AreaController::class, 'update']);
            Route::delete('/areas/{area}', [AreaController::class, 'destroy']);

            Route::post('/tables', [DiningTableController::class, 'store']);
            Route::put('/tables/layout', [DiningTableController::class, 'updateLayout']);
            Route::match(['put', 'patch'], '/tables/{table}', [DiningTableController::class, 'update']);
            Route::delete('/tables/{table}', [DiningTableController::class, 'destroy']);

            // Table QR download/print ([06.7])
            Route::get('/tables/{table}/qr', [DiningTableQrController::class, 'show']);
            Route::get('/tables/{table}/qr.svg', [DiningTableQrController::class, 'download'])
                ->name('tables.qr.download');
            Route::post('/tables/{table}/qr/rotate', [DiningTableQrController::class, 'rotate']);
        });

        // Table actions ([05.17], [07.2], [11.20])
        Route::post('/tables/{table}/close', [TableSessionController::class, 'close']);
        Route::post('/tables/{table}/force-close', [TableSessionController::class, 'forceClose']);

        // Sensitive actions & audit ([05.16], [05.17])
        Route::post('/actions/void', [SensitiveActionController::class, 'void']);
        Route::post('/actions/discount', [SensitiveActionController::class, 'discount']);
        Route::get('/audit/sensitive-actions', [SensitiveActionController::class, 'auditLog']);

        // Staff accounts & role assignment ([06.10], [06.11])
        Route::middleware('can:users.manage')->group(function () {
            Route::get('/roles/matrix', [RolePermissionController::class, 'index']);
            Route::get('/users/roles', [StaffUserController::class, 'roles']);
            Route::get('/users', [StaffUserController::class, 'index']);
            Route::post('/users', [StaffUserController::class, 'store']);
            Route::get('/users/{user}', [StaffUserController::class, 'show']);
            Route::match(['put', 'patch'], '/users/{user}', [StaffUserController::class, 'update']);
            Route::put('/users/{user}/role', [StaffUserController::class, 'updateRole']);
            Route::delete('/users/{user}', [StaffUserController::class, 'destroy']);
        });
    });
});
