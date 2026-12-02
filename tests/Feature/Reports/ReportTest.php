<?php

use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->travelTo(Carbon::parse('2026-11-10 12:00:00'));

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    $this->otherKasir = User::factory()->create(['outlet_id' => $this->otherOutlet->id]);
    $this->otherKasir->assignRole(RoleEnum::Kasir->value);
    $this->otherKasirToken = outletTokenFor($this->otherKasir, $this->otherOutlet);

    $food = MenuCategory::factory()->create(['name' => 'Makanan', 'slug' => 'makanan']);
    $drink = MenuCategory::factory()->create(['name' => 'Minuman', 'slug' => 'minuman']);

    $this->nasiGoreng = Menu::factory()->for($food, 'category')->create([
        'name' => 'Nasi Goreng',
        'price' => 30_000,
    ]);
    $this->esTeh = Menu::factory()->for($drink, 'category')->create([
        'name' => 'Es Teh',
        'price' => 10_000,
    ]);
});

afterEach(function () {
    $this->travelBack();
});

it('reports daily and monthly sales with refunds and outlet scoping ([12.11])', function () {
    $cashOrder = reportTestOrder($this->outlet, $this->kasir, [
        'tax_amount' => 11_000,
        'service_charge_amount' => 5_000,
        'discount_amount' => 2_000,
    ]);
    reportTestPayment($cashOrder, 100_000, 'cash', '2026-11-08 10:00:00');

    $qrisOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($qrisOrder, 75_000, 'qris', '2026-11-09 11:00:00');

    $refundedOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment(
        $refundedOrder,
        30_000,
        'qris',
        '2026-11-09 12:00:00',
        '2026-11-10 09:00:00',
        PaymentStatus::Refunded,
    );

    $pendingOrder = reportTestOrder($this->outlet, $this->kasir);
    Payment::factory()->for($pendingOrder)->create([
        'method' => 'qris',
        'amount' => 40_000,
        'status' => PaymentStatus::Pending,
        'paid_at' => null,
    ]);

    $otherOrder = reportTestOrder($this->otherOutlet, $this->otherKasir);
    reportTestPayment($otherOrder, 500_000, 'cash', '2026-11-09 10:00:00');

    $response = withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/sales?period=daily&from=2026-11-08&to=2026-11-10');

    $response->assertOk()
        ->assertJsonPath('data.period', 'daily')
        ->assertJsonPath('data.from', '2026-11-08')
        ->assertJsonPath('data.to', '2026-11-10')
        ->assertJsonPath('data.summary.gross_sales', 205_000)
        ->assertJsonPath('data.summary.total_refunds', 30_000)
        ->assertJsonPath('data.summary.net_sales', 175_000)
        ->assertJsonPath('data.summary.total_orders', 3)
        ->assertJsonPath('data.summary.average_order_value', 58_333)
        ->assertJsonPath('data.summary.cash_sales', 100_000)
        ->assertJsonPath('data.summary.non_cash_sales', 105_000)
        ->assertJsonPath('data.summary.tax_amount', 11_000)
        ->assertJsonPath('data.summary.service_charge_amount', 5_000)
        ->assertJsonPath('data.summary.discount_amount', 2_000)
        ->assertJsonCount(3, 'data.series')
        ->assertJsonPath('data.series.0.period', '2026-11-08')
        ->assertJsonPath('data.series.0.gross_sales', 100_000)
        ->assertJsonPath('data.series.0.total_orders', 1)
        ->assertJsonPath('data.series.1.period', '2026-11-09')
        ->assertJsonPath('data.series.1.gross_sales', 105_000)
        ->assertJsonPath('data.series.1.total_orders', 2)
        ->assertJsonPath('data.series.1.average_order_value', 52_500)
        ->assertJsonPath('data.series.2.period', '2026-11-10')
        ->assertJsonPath('data.series.2.total_refunds', 30_000)
        ->assertJsonPath('data.series.2.net_sales', -30_000)
        ->assertJsonPath('data.series.2.total_orders', 0);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/sales?period=monthly&from=2026-11-01&to=2026-11-30')
        ->assertOk()
        ->assertJsonCount(1, 'data.series')
        ->assertJsonPath('data.series.0.period', '2026-11')
        ->assertJsonPath('data.series.0.gross_sales', 205_000)
        ->assertJsonPath('data.series.0.total_refunds', 30_000)
        ->assertJsonPath('data.series.0.net_sales', 175_000)
        ->assertJsonPath('data.series.0.total_orders', 3);
});

it('reports best-selling menus and categories from settled orders ([12.12])', function () {
    $firstOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($firstOrder, 80_000, 'cash', '2026-11-08 10:00:00');
    reportTestItem($firstOrder, $this->nasiGoreng, 2);
    reportTestItem($firstOrder, $this->esTeh, 1);

    $secondOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($secondOrder, 100_000, 'qris', '2026-11-09 11:00:00');
    reportTestItem($secondOrder, $this->nasiGoreng, 3);

    $refundedOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment(
        $refundedOrder,
        10_000,
        'qris',
        '2026-11-09 12:00:00',
        '2026-11-10 09:00:00',
        PaymentStatus::Refunded,
    );
    reportTestItem($refundedOrder, $this->esTeh, 1);

    $outsideOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($outsideOrder, 500_000, 'cash', '2026-10-31 10:00:00');
    reportTestItem($outsideOrder, $this->nasiGoreng, 10);

    $menus = withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/menus?from=2026-11-08&to=2026-11-10');

    $menus->assertOk()
        ->assertJsonCount(2, 'data.menus')
        ->assertJsonPath('data.menus.0.menu_id', $this->nasiGoreng->id)
        ->assertJsonPath('data.menus.0.menu_name', 'Nasi Goreng')
        ->assertJsonPath('data.menus.0.quantity_sold', 5)
        ->assertJsonPath('data.menus.0.revenue', 150_000)
        ->assertJsonPath('data.menus.0.order_count', 2)
        ->assertJsonPath('data.menus.1.menu_name', 'Es Teh')
        ->assertJsonPath('data.menus.1.quantity_sold', 2)
        ->assertJsonPath('data.menus.1.revenue', 20_000);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/menus?from=2026-11-08&to=2026-11-10&limit=1')
        ->assertOk()
        ->assertJsonCount(1, 'data.menus');

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/categories?from=2026-11-08&to=2026-11-10')
        ->assertOk()
        ->assertJsonCount(2, 'data.categories')
        ->assertJsonPath('data.categories.0.category_name', 'Makanan')
        ->assertJsonPath('data.categories.0.quantity_sold', 5)
        ->assertJsonPath('data.categories.0.revenue', 150_000)
        ->assertJsonPath('data.categories.1.category_name', 'Minuman')
        ->assertJsonPath('data.categories.1.quantity_sold', 2)
        ->assertJsonPath('data.categories.1.revenue', 20_000);
});

it('reports gross, refund, and net totals per payment method ([12.12])', function () {
    $cashOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($cashOrder, 100_000, 'cash', '2026-11-08 10:00:00');

    $qrisOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($qrisOrder, 75_000, 'qris', '2026-11-09 11:00:00');

    $refundedOrder = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment(
        $refundedOrder,
        30_000,
        'qris',
        '2026-11-09 12:00:00',
        '2026-11-10 09:00:00',
        PaymentStatus::Refunded,
    );

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/payment-methods?from=2026-11-08&to=2026-11-10')
        ->assertOk()
        ->assertJsonCount(2, 'data.methods')
        ->assertJsonPath('data.methods.0.method', 'cash')
        ->assertJsonPath('data.methods.0.label', 'Tunai')
        ->assertJsonPath('data.methods.0.total', 100_000)
        ->assertJsonPath('data.methods.0.count', 1)
        ->assertJsonPath('data.methods.0.refunds', 0)
        ->assertJsonPath('data.methods.0.net_total', 100_000)
        ->assertJsonPath('data.methods.1.method', 'qris')
        ->assertJsonPath('data.methods.1.label', 'QRIS')
        ->assertJsonPath('data.methods.1.total', 105_000)
        ->assertJsonPath('data.methods.1.count', 2)
        ->assertJsonPath('data.methods.1.refunds', 30_000)
        ->assertJsonPath('data.methods.1.refund_count', 1)
        ->assertJsonPath('data.methods.1.net_total', 75_000);
});

it('exports reports as CSV and XLSX ([12.13])', function () {
    $order = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($order, 100_000, 'cash', '2026-11-08 10:00:00');
    reportTestItem($order, $this->nasiGoreng, 2);

    $csv = withBearerToken($this, $this->kasirToken)
        ->get('/api/reports/sales?period=daily&from=2026-11-08&to=2026-11-08&format=csv');

    $csv->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');

    expect((string) $csv->headers->get('content-disposition'))
        ->toContain('laporan-penjualan-harian-2026-11-08_2026-11-08.csv')
        ->and((string) $csv->getContent())
        ->toStartWith("\xEF\xBB\xBF")
        ->toContain('Periode')
        ->toContain('Penjualan Bruto')
        ->toContain('2026-11-08,100000');

    $xlsx = withBearerToken($this, $this->kasirToken)
        ->get('/api/reports/menus?from=2026-11-08&to=2026-11-08&format=xlsx');

    $xlsx->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $content = (string) $xlsx->getContent();

    expect($content)->toStartWith('PK');

    $path = tempnam(sys_get_temp_dir(), 'jameja-report-test-');

    expect($path)->not->toBeFalse();

    file_put_contents($path, $content);

    $zip = new ZipArchive;
    $opened = $zip->open($path);
    $sheet = $opened === true ? (string) $zip->getFromName('xl/worksheets/sheet1.xml') : '';

    if ($opened === true) {
        $zip->close();
    }

    unlink($path);

    expect($opened)->toBeTrue()
        ->and($sheet)->toContain('Nasi Goreng')
        ->and($sheet)->toContain('60000');
});

it('validates report filters and enforces the reports permission', function () {
    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/reports/sales')
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/sales?period=yearly')
        ->assertStatus(422)
        ->assertJsonValidationErrors('period');

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/sales?format=pdf')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/sales?from=2026-11-10&to=2026-11-01')
        ->assertStatus(422)
        ->assertJsonValidationErrors('from');

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/sales?from=2024-01-01&to=2026-11-10')
        ->assertStatus(422)
        ->assertJsonValidationErrors('to');

    withBearerToken($this, $this->otherKasirToken)
        ->getJson('/api/reports/sales?from=2026-11-08&to=2026-11-10')
        ->assertOk()
        ->assertJsonPath('data.summary.gross_sales', 0)
        ->assertJsonPath('data.summary.total_orders', 0);
});

it('neutralizes CSV formula prefixes and strips XML control bytes from XLSX exports', function () {
    $evilCategory = MenuCategory::factory()->create(['name' => "=CMD|'/C calc'!A0"]);
    $evilMenu = Menu::factory()->for($evilCategory, 'category')->create([
        'name' => "+SUM(1+1)\x00\x0B",
        'price' => 25_000,
    ]);

    $order = reportTestOrder($this->outlet, $this->kasir);
    reportTestPayment($order, 25_000, 'cash', '2026-11-08 10:00:00');
    reportTestItem($order, $evilMenu, 1);

    $csv = withBearerToken($this, $this->kasirToken)
        ->get('/api/reports/categories?from=2026-11-08&to=2026-11-08&format=csv')
        ->assertOk();

    $csvContent = (string) $csv->getContent();
    expect($csvContent)->toContain("'=CMD|'/C calc'!A0");

    $menuCsv = withBearerToken($this, $this->kasirToken)
        ->get('/api/reports/menus?from=2026-11-08&to=2026-11-08&format=csv')
        ->assertOk();

    expect((string) $menuCsv->getContent())->toContain("'+SUM(1+1)");

    $xlsx = withBearerToken($this, $this->kasirToken)
        ->get('/api/reports/menus?from=2026-11-08&to=2026-11-08&format=xlsx')
        ->assertOk();

    $path = tempnam(sys_get_temp_dir(), 'jameja-report-safe-');
    expect($path)->not->toBeFalse();
    file_put_contents($path, (string) $xlsx->getContent());

    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);

    expect($sheet)->toContain('+SUM(1+1)')
        ->and($sheet)->not->toContain("\x00")
        ->and($sheet)->not->toContain("\x0B");
});

function reportTestOrder(Outlet $outlet, User $openedBy, array $attributes = []): Order
{
    $table = DiningTable::factory()->for($outlet)->create();

    return Order::factory()
        ->for($outlet)
        ->for($table, 'diningTable')
        ->for($openedBy, 'openedBy')
        ->paid()
        ->create($attributes);
}

function reportTestPayment(
    Order $order,
    int $amount,
    string $method,
    string $paidAt,
    ?string $refundedAt = null,
    PaymentStatus $status = PaymentStatus::Paid,
): Payment {
    return Payment::factory()
        ->for($order)
        ->create([
            'provider' => $method === 'cash' ? 'manual' : 'midtrans',
            'method' => $method,
            'status' => $status,
            'amount' => $amount,
            'paid_at' => Carbon::parse($paidAt),
            'refunded_at' => $refundedAt !== null ? Carbon::parse($refundedAt) : null,
        ]);
}

function reportTestItem(Order $order, Menu $menu, int $quantity): OrderItem
{
    return OrderItem::query()->create([
        'order_id' => $order->id,
        'menu_id' => $menu->id,
        'menu_name' => $menu->name,
        'unit_price' => $menu->price,
        'quantity' => $quantity,
        'line_total' => $menu->price * $quantity,
        'station' => $menu->station,
        'notes' => null,
    ]);
}
