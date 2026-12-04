<?php

namespace App\Http\Controllers\Api;

use App\Enums\Permission as PermissionEnum;
use App\Enums\Role as RoleEnum;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionController
{
    public function index(): JsonResponse
    {
        return ApiResponse::success($this->buildMatrixPayload(), 'Matriks hak akses role.');
    }

    public function update(Request $request): JsonResponse
    {
        $staffRoleValues = RoleEnum::staffValues();
        $permissionValues = PermissionEnum::values();

        $validated = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'array'],
            'roles.*.*' => ['required', 'string', Rule::in($permissionValues)],
        ]);

        /** @var array<string, array<int, string>> $submittedRoles */
        $submittedRoles = $validated['roles'];

        foreach (array_keys($submittedRoles) as $roleKey) {
            if ($roleKey === RoleEnum::Admin->value) {
                return ApiResponse::validationError(
                    ['roles.admin' => ['Hak akses peran Admin bersifat permanen dan tidak dapat diubah.']],
                    'Peran Admin tidak dapat diubah.',
                );
            }

            if (! in_array($roleKey, $staffRoleValues, true)) {
                return ApiResponse::validationError(
                    ["roles.{$roleKey}" => ["Peran \"{$roleKey}\" tidak dikenali."]],
                    'Peran tidak valid.',
                );
            }
        }

        DB::transaction(function () use ($submittedRoles): void {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            foreach (PermissionEnum::cases() as $permission) {
                Permission::findOrCreate($permission->value, 'web');
            }

            foreach ($submittedRoles as $roleKey => $permissions) {
                $roleModel = Role::findOrCreate($roleKey, 'web');
                $uniquePermissions = array_values(array_unique($permissions));
                $roleModel->syncPermissions($uniquePermissions);
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        activity('roles')
            ->causedBy($request->user())
            ->withProperties(['roles' => $submittedRoles])
            ->log('Memperbarui matriks hak akses role staff.');

        return ApiResponse::success($this->buildMatrixPayload(), 'Matriks hak akses berhasil diperbarui.');
    }

    public function reset(Request $request): JsonResponse
    {
        DB::transaction(function (): void {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            foreach (PermissionEnum::cases() as $permission) {
                Permission::findOrCreate($permission->value, 'web');
            }

            foreach (RoleEnum::cases() as $roleEnum) {
                $roleModel = Role::findOrCreate($roleEnum->value, 'web');
                $roleModel->syncPermissions($roleEnum->defaultPermissions());
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        activity('roles')
            ->causedBy($request->user())
            ->log('Mengembalikan matriks hak akses role ke standar awal.');

        return ApiResponse::success($this->buildMatrixPayload(), 'Matriks hak akses dikembalikan ke default.');
    }

    /**
     * @return array{
     *   roles: array<int, array{role: string, label: string, is_immutable: bool, permissions: array<int, string>}>,
     *   permissions: array<int, array{key: string, label: string, is_sensitive: bool}>,
     *   defaults: array<string, array<int, string>>
     * }
     */
    private function buildMatrixPayload(): array
    {
        $dbRoles = Role::query()
            ->with('permissions')
            ->whereIn('name', RoleEnum::values())
            ->get()
            ->keyBy('name');

        $rolesPayload = [];
        $defaultsPayload = [];

        foreach (RoleEnum::cases() as $roleEnum) {
            /** @var Role|null $roleModel */
            $roleModel = $dbRoles->get($roleEnum->value);
            $granted = $roleModel !== null
                ? $roleModel->permissions->pluck('name')->values()->all()
                : $roleEnum->defaultPermissions();

            $rolesPayload[] = [
                'role' => $roleEnum->value,
                'label' => $roleEnum->label(),
                'is_immutable' => $roleEnum === RoleEnum::Admin,
                'permissions' => $granted,
            ];

            $defaultsPayload[$roleEnum->value] = $roleEnum->defaultPermissions();
        }

        $permissionsPayload = array_map(
            fn (PermissionEnum $perm): array => [
                'key' => $perm->value,
                'label' => $perm->label(),
                'is_sensitive' => $perm->isSensitive(),
            ],
            PermissionEnum::cases(),
        );

        return [
            'roles' => $rolesPayload,
            'permissions' => $permissionsPayload,
            'defaults' => $defaultsPayload,
        ];
    }
}
