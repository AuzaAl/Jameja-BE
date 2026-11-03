<?php

use App\Enums\Role;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('sends a reset link pointing to the frontend', function () {
    Notification::fake();

    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
        ->assertOk()
        ->assertJsonPath('success', true);

    Notification::assertSentTo(
        $user,
        ResetPasswordNotification::class,
        function (ResetPasswordNotification $notification) use ($user): bool {
            $mail = $notification->toMail($user);

            return is_string($mail->actionUrl)
                && str_starts_with($mail->actionUrl, rtrim((string) config('app.frontend_url'), '/').'/reset-password?');
        },
    );
});

it('responds generically for unknown emails', function () {
    Notification::fake();

    $this->postJson('/api/auth/forgot-password', ['email' => 'missing@jameja.test'])
        ->assertOk()
        ->assertJsonPath('success', true);

    Notification::assertNothingSent();
});

it('resets the password, revokes tokens, and clears security flags', function () {
    $user = User::factory()->create([
        'pin_failed_attempts' => 5,
        'pin_locked_until' => now()->addMinutes(5),
        'must_change_password' => true,
    ]);
    $user->assignRole(Role::Admin->value);
    $user->createToken('existing-device');

    $token = Password::createToken($user);

    $this->postJson('/api/auth/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertOk();

    $user->refresh();

    expect(Hash::check('new-password', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeFalse()
        ->and($user->pin_failed_attempts)->toBe(0)
        ->and($user->pin_locked_until)->toBeNull()
        ->and($user->tokens()->count())->toBe(0);
});

it('rejects an invalid reset token', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $this->postJson('/api/auth/reset-password', [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'password_reset_failed');
});
