<?php

use App\Models\DiningTable;
use App\Models\Outlet;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('adds security headers to API and general responses ([14.7])', function () {
    $response = $this->getJson('/api/health');

    $response->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
});

it('rate limits public QR session endpoints ([14.6])', function () {
    $outlet = Outlet::factory()->create();
    $table = DiningTable::factory()->for($outlet)->create([
        'qr_token' => 'test-qr-token-123',
    ]);

    // Hit qr session endpoint 31 times
    for ($i = 0; $i < 30; $i++) {
        $this->postJson('/api/qr/test-qr-token-123/session')
            ->assertStatus(409); // 409 if auto-open disabled, but not 429
    }

    $response = $this->postJson('/api/qr/test-qr-token-123/session');
    $response->assertStatus(429);
});
