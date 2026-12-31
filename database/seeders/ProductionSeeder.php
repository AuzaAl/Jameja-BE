<?php

namespace Database\Seeders;

use App\Enums\Role as RoleEnum;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Clean production seeder: seeds roles/permissions and one initial Super Admin
 * without any @jameja.test demo accounts or hardcoded demo PINs.
 */
class ProductionSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RoleSeeder::class);

        $email = trim((string) config('auth.initial_admin.email', ''));
        $password = (string) config('auth.initial_admin.password', '');
        $name = trim((string) config('auth.initial_admin.name', 'Super Admin'));

        if ($email === '' || strlen($password) < 12) {
            throw new RuntimeException(
                'Set ADMIN_EMAIL and ADMIN_PASSWORD (min 12 chars) before running ProductionSeeder.'
            );
        }

        $admin = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => $password,
                'pin' => null,
                'pin_failed_attempts' => 0,
                'pin_locked_until' => null,
                'must_change_password' => true,
                'password_changed_at' => null,
                'outlet_id' => null,
                'phone' => null,
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );

        $admin->syncRoles([RoleEnum::Admin->value]);
    }
}
