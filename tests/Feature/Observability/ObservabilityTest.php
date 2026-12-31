<?php

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('reuses a valid incoming request id', function () {
    $this->withHeader('X-Request-ID', 'req-abc-123')
        ->getJson('/api/health')
        ->assertOk()
        ->assertHeader('X-Request-ID', 'req-abc-123');
});

it('generates a request id when the incoming header is invalid', function () {
    $response = $this->withHeader('X-Request-ID', str_repeat('a', 129))
        ->getJson('/api/health')
        ->assertOk();

    expect($response->headers->get('X-Request-ID'))
        ->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');
});

it('adds the request id to error responses', function () {
    $this->getJson('/api/does-not-exist')
        ->assertNotFound()
        ->assertHeader('X-Request-ID');
});

it('logs completed requests with correlated context', function () {
    Log::spy();

    $this->withHeader('X-Request-ID', 'req-log-123')
        ->getJson('/api/auth/me')
        ->assertUnauthorized()
        ->assertHeader('X-Request-ID', 'req-log-123');

    Log::shouldHaveReceived('warning')
        ->with('request.completed', Mockery::on(fn (array $context): bool => $context['request_id'] === 'req-log-123'
            && $context['status'] === 401
            && $context['http_method'] === 'GET'
            && $context['http_path'] === '/api/auth/me'
            && is_float($context['duration_ms'])))
        ->once();
});

it('formats application logs as structured json', function () {
    $path = storage_path('logs/observability-test-'.uniqid().'.log');

    config(['logging.channels.json_test' => [
        'driver' => 'single',
        'path' => $path,
        'level' => 'debug',
        'formatter' => JsonFormatter::class,
        'formatter_with' => ['includeStacktraces' => false],
    ]]);

    Log::channel('json_test')->info('request.completed', [
        'request_id' => 'req-json-123',
        'status' => 200,
    ]);

    $payload = json_decode(trim((string) file_get_contents($path)), true);

    expect($payload['message'])->toBe('request.completed')
        ->and($payload['context']['request_id'])->toBe('req-json-123')
        ->and($payload['context']['status'])->toBe(200);

    @unlink($path);
});

it('allows admins to view the pulse dashboard', function () {
    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $this->actingAs($admin)
        ->get('/pulse')
        ->assertOk();
});

it('blocks non-admins and guests from the pulse dashboard', function () {
    $kasir = User::factory()->create();
    $kasir->assignRole(Role::Kasir->value);

    $this->actingAs($kasir)
        ->get('/pulse')
        ->assertForbidden();

    app('auth')->forgetGuards();

    $this->get('/pulse')->assertForbidden();
});

it('reports database check status in /api/health', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertJsonPath('data.checks.database', 'ok');
});

it('allows only admins to pass the viewHorizon gate', function () {
    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $kasir = User::factory()->create();
    $kasir->assignRole(Role::Kasir->value);

    expect(Gate::forUser($admin)->allows('viewHorizon'))->toBeTrue()
        ->and(Gate::forUser($kasir)->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::forUser(null)->allows('viewHorizon'))->toBeFalse();
});
