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
        ->assertJsonPath('data.rounding_increment', 0);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/settings/operational', [
            'tax_percent' => 11,
            'service_charge_percent' => 5,
            'rounding_increment' => 100,
        ])
        ->assertOk()
        ->assertJsonPath('data.outlet_id', $this->outlet->id)
        ->assertJsonPath('data.tax_percent', 11)
        ->assertJsonPath('data.service_charge_percent', 5)
        ->assertJsonPath('data.rounding_increment', 100);

    $setting = OperationalSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();

    expect((float) $setting->tax_percent)->toBe(11.0)
        ->and((float) $setting->service_charge_percent)->toBe(5.0)
        ->and($setting->rounding_increment)->toBe(100);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/settings/operational')
        ->assertOk()
        ->assertJsonPath('data.tax_percent', 11)
        ->assertJsonPath('data.service_charge_percent', 5)
        ->assertJsonPath('data.rounding_increment', 100);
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
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tax_percent', 'service_charge_percent', 'rounding_increment']);

    expect(OperationalSetting::query()->count())->toBe(0);
});
