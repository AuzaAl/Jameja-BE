<?php

use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['idempotency'])->group(function () {
        Route::post('/test/idempotent-order', function () {
            return response()->json([
                'success' => true,
                'data' => [
                    'order_id' => 999,
                    'timestamp' => now()->timestamp,
                ],
            ]);
        });

        Route::post('/test/idempotent-error', function () {
            return response()->json([
                'success' => false,
                'message' => 'Stok habis',
            ], 422);
        });
    });
});

it('replays cached response for repeated idempotency key', function () {
    $key = 'test-key-'.uniqid();

    $response1 = $this->withHeader('Idempotency-Key', $key)
        ->postJson('/test/idempotent-order');

    $response1->assertOk()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('success', true);

    $originalTimestamp = $response1->json('data.timestamp');

    // Simulate 2nd request with same idempotency key
    $response2 = $this->withHeader('Idempotency-Key', $key)
        ->postJson('/test/idempotent-order');

    $response2->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.timestamp', $originalTimestamp);
});

it('does not cache failed requests allowing retry', function () {
    $key = 'error-key-'.uniqid();

    $this->withHeader('Idempotency-Key', $key)
        ->postJson('/test/idempotent-error')
        ->assertStatus(422)
        ->assertHeader('Idempotent-Replayed', 'false');

    // Retry should not return replayed response, but execute again
    $this->withHeader('Idempotency-Key', $key)
        ->postJson('/test/idempotent-error')
        ->assertStatus(422)
        ->assertHeader('Idempotent-Replayed', 'false');
});
