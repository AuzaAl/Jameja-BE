<?php

use App\Enums\Role as RoleEnum;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);
});

it('lets an admin read and update operational tax, service, and rounding settings ([10.11])', function () {
    withBearerToken($this, $this->adminToken)
        ->getJson('/api/settings/operational')
        ->assertOk()
        ->assertJsonPath('data.tax_percent', 0)
        ->assertJsonPath('data.service_charge_percent', 0)
        ->assertJsonPath('data.rounding_increment', 0)
        ->assertJsonPath('data.pay_at_end', true);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/settings/operational', [
            'tax_percent' => 11,
            'service_charge_percent' => 5,
            'rounding_increment' => 100,
            'pay_at_end' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.outlet_id', $this->outlet->id)
        ->assertJsonPath('data.tax_percent', 11)
        ->assertJsonPath('data.service_charge_percent', 5)
        ->assertJsonPath('data.rounding_increment', 100)
        ->assertJsonPath('data.pay_at_end', false);

    $setting = OperationalSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();

    expect((float) $setting->tax_percent)->toBe(11.0)
        ->and((float) $setting->service_charge_percent)->toBe(5.0)
        ->and($setting->rounding_increment)->toBe(100)
        ->and($setting->pay_at_end)->toBeFalse();

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/settings/operational')
        ->assertOk()
        ->assertJsonPath('data.tax_percent', 11)
        ->assertJsonPath('data.service_charge_percent', 5)
        ->assertJsonPath('data.rounding_increment', 100)
        ->assertJsonPath('data.pay_at_end', false);
});

it('keeps the existing pay-at-end mode when the field is omitted ([12.3])', function () {
    OperationalSetting::factory()->create([
        'outlet_id' => $this->outlet->id,
        'pay_at_end' => false,
    ]);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/settings/operational', [
            'tax_percent' => 10,
            'service_charge_percent' => 0,
            'rounding_increment' => 0,
        ])
        ->assertOk()
        ->assertJsonPath('data.pay_at_end', false);
});

it('validates operational settings and blocks users without outlet management permission ([10.11])', function () {
    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/settings/operational')
        ->assertForbidden();

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/settings/operational', [
            'tax_percent' => 101,
            'service_charge_percent' => -1,
            'rounding_increment' => 10_001,
            'pay_at_end' => 'not-a-boolean',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tax_percent', 'service_charge_percent', 'rounding_increment', 'pay_at_end']);

    expect(OperationalSetting::query()->count())->toBe(0);
});

it('persists receipt, open-table policy, shift cash rules, printer routing, and outlet profile updates', function () {
    withBearerToken($this, $this->adminToken)
        ->putJson('/api/settings/operational', [
            'tax_percent' => 10,
            'service_charge_percent' => 5,
            'rounding_increment' => 100,
            'pay_at_end' => false,
            'receipt_contact' => '0812-0000-9999 · NIB 123',
            'receipt_header' => 'Welcome · WiFi: JaMejaGuest',
            'receipt_footer' => 'Terima kasih · Scan QR Review',
            'auto_open_session_on_qr' => true,
            'require_opening_cash' => false,
            'blind_cash_count' => false,
            'default_opening_cash' => 750000,
            'cash_tolerance_amount' => 25000,
            'auto_lock_minutes' => 15,
            'printer_routing' => [
                [
                    'id' => 'prn-kitchen',
                    'name' => 'Kitchen Station',
                    'deviceModel' => 'EPSON TM-T82 · 192.168.1.50',
                    'status' => 'Online',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.receipt_header', 'Welcome · WiFi: JaMejaGuest')
        ->assertJsonPath('data.auto_open_session_on_qr', true)
        ->assertJsonPath('data.default_opening_cash', 750000)
        ->assertJsonPath('data.auto_lock_minutes', 15);

    $otherOutlet = Outlet::factory()->create(['is_active' => false]);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/outlets?include_inactive=1')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    withBearerToken($this, $this->adminToken)
        ->putJson("/api/outlets/{$otherOutlet->id}", [
            'name' => 'Cabang Kemang Baru',
            'operating_hours' => '08:00 – 22:00 WIB',
            'is_active' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Cabang Kemang Baru')
        ->assertJsonPath('data.operating_hours', '08:00 – 22:00 WIB')
        ->assertJsonPath('data.is_active', true);

    withBearerToken($this, $this->adminToken)
        ->putJson("/api/outlets/{$this->outlet->id}", [
            'is_active' => false,
        ])
        ->assertStatus(422);

    withBearerToken($this, $this->kasirToken)
        ->putJson("/api/outlets/{$otherOutlet->id}", [
            'name' => 'Bypass',
        ])
        ->assertForbidden();
});
