<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Role;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

#[Fillable([
    'name',
    'email',
    'password',
    'pin',
    'pin_failed_attempts',
    'pin_locked_until',
    'must_change_password',
    'password_changed_at',
    'outlet_id',
    'phone',
    'is_active',
])]
#[Hidden(['password', 'pin', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable;

    protected string $guard_name = 'web';

    /**
     * Configure Spatie Activitylog options for the User model.
     * Logs profile changes (e.g. name/email) for audit trail (void/discount actions are
     * logged separately where they occur).
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Outlet tempat user bekerja (null untuk admin pusat).
     *
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * Admin dapat mengakses semua outlet; staff hanya outlet yang ditugaskan.
     */
    public function canAccessOutlet(int $outletId): bool
    {
        if ($this->hasRole(Role::Admin->value)) {
            return true;
        }

        return $this->outlet_id !== null && (int) $this->outlet_id === $outletId;
    }

    /**
     * Supervisor, kasir, dan waiter dapat menggunakan autentikasi PIN.
     */
    public function canUsePin(): bool
    {
        return $this->hasAnyRole([
            Role::Supervisor->value,
            Role::Kasir->value,
            Role::Waiter->value,
        ]);
    }

    public function isPinLocked(): bool
    {
        $lockedUntil = $this->pinLockedUntil();

        return $lockedUntil !== null && $lockedUntil->isFuture();
    }

    public function pinLockRemainingSeconds(): int
    {
        $lockedUntil = $this->pinLockedUntil();

        if ($lockedUntil === null || ! $lockedUntil->isFuture()) {
            return 0;
        }

        return max(0, (int) ceil($lockedUntil->getTimestamp() - now()->getTimestamp()));
    }

    public function pinLockedUntilIso(): ?string
    {
        return $this->pinLockedUntil()?->toIso8601String();
    }

    public function passwordChangedAtIso(): ?string
    {
        $value = $this->getAttribute('password_changed_at');

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->toIso8601String();
        }

        return is_string($value) && $value !== '' ? Carbon::parse($value)->toIso8601String() : null;
    }

    public function registerFailedPinAttempt(): void
    {
        $lockedUntil = $this->pinLockedUntil();

        if ($lockedUntil !== null && $lockedUntil->isPast()) {
            $this->pin_failed_attempts = 0;
            $this->pin_locked_until = null;
        }

        $this->pin_failed_attempts = (int) $this->pin_failed_attempts + 1;

        $maxAttempts = max(1, (int) config('auth.pin.max_attempts', 5));

        if ($this->pin_failed_attempts >= $maxAttempts) {
            $lockMinutes = max(1, (int) config('auth.pin.lock_minutes', 5));
            $this->pin_locked_until = now()->addMinutes($lockMinutes);
        }

        $this->save();
    }

    public function clearPinFailures(): void
    {
        if ($this->pin_failed_attempts === 0 && $this->pin_locked_until === null) {
            return;
        }

        $this->forceFill([
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();
    }

    /**
     * Kirim tautan reset password ke halaman frontend, bukan route backend.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    private function pinLockedUntil(): ?Carbon
    {
        $value = $this->getAttribute('pin_locked_until');

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'pin' => 'hashed',
            'pin_failed_attempts' => 'integer',
            'pin_locked_until' => 'datetime',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
