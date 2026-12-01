<?php

namespace Database\Seeders;

use App\Enums\Role as RoleEnum;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /**
     * Seed one demo account per role for each outlet.
     */
    public function run(): void
    {
        $pusat = Outlet::where('slug', 'jameja-pusat')->firstOrFail();
        $cabang = Outlet::where('slug', 'jameja-cabang')->firstOrFail();

        /** @var array<int, array{name: string, email: string, role: RoleEnum, outlet: Outlet|null, pin: string|null, must_change_password: bool}> $users */
        $users = [
            ['name' => 'Admin JaMeja', 'email' => 'admin@jameja.test', 'role' => RoleEnum::Admin, 'outlet' => null, 'pin' => null, 'must_change_password' => false],
            ['name' => 'Supervisor Pusat', 'email' => 'supervisor.pusat@jameja.test', 'role' => RoleEnum::Supervisor, 'outlet' => $pusat, 'pin' => '123456', 'must_change_password' => false],
            ['name' => 'Kasir Pusat', 'email' => 'kasir.pusat@jameja.test', 'role' => RoleEnum::Kasir, 'outlet' => $pusat, 'pin' => '1234', 'must_change_password' => false],
            ['name' => 'Waiter Pusat', 'email' => 'waiter.pusat@jameja.test', 'role' => RoleEnum::Waiter, 'outlet' => $pusat, 'pin' => '1234', 'must_change_password' => false],
            ['name' => 'Dapur Pusat', 'email' => 'kitchen.pusat@jameja.test', 'role' => RoleEnum::Kitchen, 'outlet' => $pusat, 'pin' => null, 'must_change_password' => false],
            ['name' => 'Bar Pusat', 'email' => 'bar.pusat@jameja.test', 'role' => RoleEnum::Bar, 'outlet' => $pusat, 'pin' => null, 'must_change_password' => false],
            ['name' => 'Kasir Cabang', 'email' => 'kasir.cabang@jameja.test', 'role' => RoleEnum::Kasir, 'outlet' => $cabang, 'pin' => '1234', 'must_change_password' => false],
            ['name' => 'Waiter Cabang', 'email' => 'waiter.cabang@jameja.test', 'role' => RoleEnum::Waiter, 'outlet' => $cabang, 'pin' => '1234', 'must_change_password' => false],
            ['name' => 'Dapur Cabang', 'email' => 'kitchen.cabang@jameja.test', 'role' => RoleEnum::Kitchen, 'outlet' => $cabang, 'pin' => null, 'must_change_password' => false],
            ['name' => 'Bar Cabang', 'email' => 'bar.cabang@jameja.test', 'role' => RoleEnum::Bar, 'outlet' => $cabang, 'pin' => null, 'must_change_password' => false],
            ['name' => 'Kasir Baru Pusat', 'email' => 'baru.pusat@jameja.test', 'role' => RoleEnum::Kasir, 'outlet' => $pusat, 'pin' => '1234', 'must_change_password' => true],
        ];

        foreach ($users as $userData) {
            $user = User::updateOrCreate(
                ['email' => $userData['email']],
                [
                    'name' => $userData['name'],
                    'password' => 'password',
                    'pin' => $userData['pin'],
                    'pin_failed_attempts' => 0,
                    'pin_locked_until' => null,
                    'must_change_password' => $userData['must_change_password'],
                    'password_changed_at' => $userData['must_change_password'] ? null : now(),
                    'outlet_id' => $userData['outlet']?->getKey(),
                    'phone' => null,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ],
            );

            $user->syncRoles([$userData['role']->value]);
        }
    }
}
