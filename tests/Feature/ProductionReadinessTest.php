<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Events\MenuAvailabilityChanged;
use App\Jobs\ExpirePendingQrisPaymentsJob;
use App\Jobs\SendOperationalAlertEmailJob;
use App\Mail\OrderReceiptMail;
use App\Mail\SensitiveActionAlertMail;
use App\Models\Area;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\User;
use App\Models\Voucher;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->outlet = Outlet::factory()->create(['slug' => 'jameja-pusat', 'name' => 'JaMeja Pusat']);
    $this->area = Area::factory()->for($this->outlet)->create(['name' => 'Outdoor']);
    $this->table = DiningTable::factory()->for($this->outlet)->for($this->area)->create([
        'code' => 'OUT-01',
        'qr_token' => 'tok9xk4mp2qr',
    ]);
    $this->category = MenuCategory::factory()->create(['name' => 'Makanan', 'icon' => 'utensils']);
    $this->menu = Menu::factory()->for($this->category, 'category')->create([
        'name' => 'Ayam Bakar Madu',
        'sku' => 'MKN-001',
        'price' => 45_000,
        'cost_price' => 18_000,
    ]);

    $this->admin = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->admin->assignRole(Role::Admin->value);
    $this->adminToken = $this->admin->createToken('pest')->plainTextToken;
    $this->admin->tokens()->update(['outlet_id' => $this->outlet->id]);
});

it('resolves clean semantic QR URLs, records daily scans, and rejects rotated tokens', function () {
    $this->getJson('/api/qr/resolve/jameja-pusat/OUT-01?token=tok9xk4mp2qr')
        ->assertOk()
        ->assertJsonPath('data.token', 'tok9xk4mp2qr')
        ->assertJsonPath('data.table.code', 'OUT-01')
        ->assertJsonPath('data.outlet.slug', 'jameja-pusat');

    expect($this->table->fresh()?->scansTodayCount())->toBe(1);

    $this->getJson('/api/qr/resolve/jameja-pusat/OUT-01?token=wrong-token')
        ->assertStatus(409)
        ->assertJsonPath('code', 'qr_token_rotated');
});

it('manages promo banners and vouchers via CMS and applies vouchers on QR orders', function () {
    OperationalSetting::query()->updateOrCreate(
        ['outlet_id' => $this->outlet->id],
        ['auto_open_session_on_qr' => true],
    );

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/promos', [
            'title' => 'Promo Ayam Bakar',
            'subtitle' => 'Hemat 15rb dengan kode PROMO15',
            'target_menu_id' => $this->menu->id,
            'voucher_code' => 'promo15',
            'is_active' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.voucher_code', 'PROMO15');

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/vouchers', [
            'code' => 'promo15',
            'name' => 'Diskon 15rb',
            'type' => 'fixed',
            'value' => 15_000,
            'min_order_amount' => 40_000,
            'usage_limit' => 2,
        ])
        ->assertCreated()
        ->assertJsonPath('data.code', 'PROMO15');

    // QR menu reflects newly created promo (cache invalidated) & dynamic category icon
    $this->getJson('/api/qr/tok9xk4mp2qr/menu')
        ->assertOk()
        ->assertJsonPath('data.promos.0.title', 'Promo Ayam Bakar')
        ->assertJsonPath('data.categories.0.icon', 'utensils');

    // Validate voucher on QR
    $this->postJson('/api/qr/tok9xk4mp2qr/vouchers/validate', [
        'code' => 'PROMO15',
        'subtotal' => 90_000,
    ])
        ->assertOk()
        ->assertJsonPath('data.discount_amount', 15_000);

    // Submit QR order with voucher_code (auto_open_session_on_qr read from OperationalSetting DB)
    $orderRes = $this->withHeader('Idempotency-Key', 'qr-voucher-order-1')
        ->postJson('/api/qr/tok9xk4mp2qr/orders', [
            'voucher_code' => 'PROMO15',
            'items' => [
                ['menu_id' => $this->menu->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.order.subtotal', 90_000)
        ->assertJsonPath('data.order.discount_amount', 15_000)
        ->assertJsonPath('data.order.voucher_code', 'PROMO15')
        ->assertJsonPath('data.order.total_amount', 75_000);

    expect(Voucher::query()->where('code', 'PROMO15')->value('used_count'))->toBe(1);

    // Dynamic notifications feed reflects real order + active promo (no Butter Chicken mocks)
    $sessionToken = (string) $orderRes->json('data.order.session_token');
    $this->withHeader('X-Qr-Session', $sessionToken)
        ->getJson('/api/qr/tok9xk4mp2qr/notifications')
        ->assertOk()
        ->assertJsonPath('data.table_code', 'OUT-01')
        ->assertJsonStructure(['data' => ['notifications' => [['id', 'category', 'title', 'message']]]]);
});

it('persists outlet payment methods, settlement, and notification preferences in DB', function () {
    withBearerToken($this, $this->adminToken)
        ->putJson('/api/settings/operational', [
            'tax_percent' => 10,
            'service_charge_percent' => 5,
            'mdr_bearer' => 'Ditanggung Restoran',
            'settlement_account' => [
                'bankName' => 'Bank Central Asia (BCA)',
                'accountNumber' => '8800123456',
                'accountHolder' => 'PT JaMeja Nusantara',
                'status' => 'Terverifikasi',
            ],
            'notification_preferences' => [
                'lowStock' => true,
                'lowStockThreshold' => 3,
                'voidAlert' => true,
                'dailyDigest' => true,
                'digestChannel' => 'email',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.settlement_account.bankName', 'Bank Central Asia (BCA)')
        ->assertJsonPath('data.notification_preferences.digestChannel', 'email');

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/outlet/config')
        ->assertOk()
        ->assertJsonPath('data.settings.tax_percent', 10);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/system/health-summary')
        ->assertOk()
        ->assertJsonPath('data.database.ok', true);
});

it('broadcasts menu availability changes and expires overdue QRIS payments', function () {
    Event::fake([MenuAvailabilityChanged::class]);

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/menus/'.$this->menu->id.'/availability', [
            'is_available' => false,
        ])
        ->assertOk();

    Event::assertDispatched(MenuAvailabilityChanged::class, fn ($event) => $event->menu->id === $this->menu->id && ! $event->menu->is_available);

    $order = Order::factory()->for($this->outlet)->for($this->table, 'diningTable')->create([
        'status' => OrderStatus::New,
        'payment_status' => PaymentStatus::Pending,
        'subtotal' => 45_000,
        'total_amount' => 45_000,
    ]);

    $payment = Payment::factory()->for($order)->create([
        'method' => 'qris',
        'status' => PaymentStatus::Pending,
        'expires_at' => now()->subMinutes(5),
    ]);

    (new ExpirePendingQrisPaymentsJob)->handle();

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Failed)
        ->and($order->fresh()?->payment_status)->toBe(PaymentStatus::Unpaid);
});

it('sends operational void alert emails and customer e-receipts via Mailpit/SMTP', function () {
    Mail::fake();

    (new SendOperationalAlertEmailJob(
        outletId: $this->outlet->id,
        alertTitle: 'Void Item Test',
        summary: 'Test void summary',
        details: ['Order' => 'ORD-TEST-1'],
    ))->handle();

    Mail::assertSent(SensitiveActionAlertMail::class);

    $order = Order::factory()->for($this->outlet)->for($this->table, 'diningTable')->create([
        'status' => OrderStatus::Served,
        'subtotal' => 45_000,
        'total_amount' => 45_000,
    ]);

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/orders/'.$order->id.'/email-receipt', [
            'email' => 'tamu@example.com',
        ])
        ->assertOk();

    Mail::assertQueued(OrderReceiptMail::class, fn (OrderReceiptMail $mail) => $mail->hasTo('tamu@example.com'));
});

it('uploads, replaces, and clears local promo banner images safely', function () {
    Storage::fake('public');

    $bannerRes = withBearerToken($this, $this->adminToken)
        ->postJson('/api/promos', [
            'title' => 'Banner Upload Test',
            'is_active' => true,
        ])
        ->assertCreated();

    $bannerId = (int) $bannerRes->json('data.id');
    $tinyPng = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

    $firstUpload = withBearerToken($this, $this->adminToken)
        ->postJson('/api/promos/'.$bannerId.'/image', [
            'image' => UploadedFile::fake()->createWithContent('promo-1.png', $tinyPng),
        ])
        ->assertOk();

    $firstPath = (string) $firstUpload->json('data.image_path');
    expect($firstPath)->not->toBe('');
    Storage::disk('public')->assertExists($firstPath);

    $secondUpload = withBearerToken($this, $this->adminToken)
        ->postJson('/api/promos/'.$bannerId.'/image', [
            'image' => UploadedFile::fake()->createWithContent('promo-2.png', $tinyPng),
        ])
        ->assertOk();

    $secondPath = (string) $secondUpload->json('data.image_path');
    expect($secondPath)->not->toBe($firstPath);
    Storage::disk('public')->assertMissing($firstPath);
    Storage::disk('public')->assertExists($secondPath);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/promos/'.$bannerId, [
            'image_path' => null,
        ])
        ->assertOk()
        ->assertJsonPath('data.image_path', null)
        ->assertJsonPath('data.image_url', null);

    Storage::disk('public')->assertMissing($secondPath);
});
