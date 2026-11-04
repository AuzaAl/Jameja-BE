<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StaffUserController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $request->validate([
            'role' => ['sometimes', Rule::in(Role::staffValues())],
            'is_active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'string', 'max:100'],
        ]);

        $users = User::query()
            ->where('outlet_id', $outletId)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', Role::Admin->value))
            ->with(['outlet', 'roles', 'permissions'])
            ->when($request->filled('role'), fn ($query) => $query->whereHas(
                'roles',
                fn ($roleQuery) => $roleQuery->where('name', $request->string('role')->toString()),
            ))
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = '%'.$request->string('search')->toString().'%';

                $query->where(function ($query) use ($search) {
                    $query->whereLike('name', $search, caseSensitive: false)
                        ->orWhereLike('email', $search, caseSensitive: false)
                        ->orWhereLike('phone', $search, caseSensitive: false);
                });
            })
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            UserResource::collection($users),
            'Daftar akun staff.',
        );
    }

    public function roles(): JsonResponse
    {
        $roles = array_map(
            fn (Role $role): array => [
                'value' => $role->value,
                'label' => $role->label(),
            ],
            Role::staffCases(),
        );

        return ApiResponse::success($roles, 'Daftar role staff.');
    }

    public function show(Request $request, User $user, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if (! $this->isManagedStaff($user, $outletId)) {
            return ApiResponse::notFound('Akun staff tidak ditemukan pada outlet aktif.');
        }

        $user->load(['outlet', 'roles', 'permissions']);

        return ApiResponse::success(
            new UserResource($user),
            'Detail akun staff.',
        );
    }

    public function store(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $this->normalizeInput($request);

        $mustChangePassword = $request->boolean('must_change_password', true);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
            'pin' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4,8}$/'],
            'role' => ['sometimes', 'nullable', Rule::in(Role::staffValues())],
            'must_change_password' => ['sometimes', 'boolean'],
        ]);

        $role = $validated['role'] ?? null;

        unset($validated['role']);

        $validated['outlet_id'] = $outletId;
        $validated['is_active'] = true;
        $validated['email_verified_at'] = now();
        $validated['must_change_password'] = $mustChangePassword;
        $validated['password_changed_at'] = $mustChangePassword ? null : now();
        $validated['pin_failed_attempts'] = 0;
        $validated['pin_locked_until'] = null;

        $user = DB::transaction(function () use ($validated, $role): User {
            $user = User::query()->create($validated);

            if (is_string($role) && $role !== '') {
                $user->assignRole($role);
            }

            return $user;
        });

        $user->load(['outlet', 'roles', 'permissions']);

        return ApiResponse::created(
            new UserResource($user),
            'Akun staff berhasil dibuat.',
        );
    }

    public function update(Request $request, User $user, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if (! $this->isManagedStaff($user, $outletId)) {
            return ApiResponse::notFound('Akun staff tidak ditemukan pada outlet aktif.');
        }

        $this->normalizeInput($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'password' => ['sometimes', 'required', 'string', 'confirmed', Password::min(8)],
            'pin' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4,8}$/'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $passwordChanged = array_key_exists('password', $validated);
        $deactivated = array_key_exists('is_active', $validated)
            && ! $request->boolean('is_active');

        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }

        if ($passwordChanged) {
            $validated['must_change_password'] = true;
            $validated['password_changed_at'] = null;
        }

        $user->update($validated);

        if ($request->has('pin')) {
            $user->clearPinFailures();
        }

        if ($passwordChanged || $deactivated) {
            $user->tokens()->delete();
        }

        $user->load(['outlet', 'roles', 'permissions']);

        return ApiResponse::success(
            new UserResource($user->refresh()),
            'Akun staff berhasil diperbarui.',
        );
    }

    public function updateRole(Request $request, User $user, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if (! $this->isManagedStaff($user, $outletId)) {
            return ApiResponse::notFound('Akun staff tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'role' => ['required', Rule::in(Role::staffValues())],
        ]);

        $user->syncRoles([$validated['role']]);
        $user->load(['outlet', 'roles', 'permissions']);

        return ApiResponse::success(
            new UserResource($user),
            'Role staff berhasil diperbarui.',
        );
    }

    public function destroy(Request $request, User $user, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if (! $this->isManagedStaff($user, $outletId)) {
            return ApiResponse::notFound('Akun staff tidak ditemukan pada outlet aktif.');
        }

        if ($user->is($request->user())) {
            return ApiResponse::conflict('Anda tidak dapat menonaktifkan akun sendiri.');
        }

        $user->forceFill(['is_active' => false])->save();
        $user->clearPinFailures();
        $user->tokens()->delete();
        $user->load(['outlet', 'roles', 'permissions']);

        return ApiResponse::success(
            new UserResource($user->refresh()),
            'Akun staff berhasil dinonaktifkan.',
        );
    }

    private function isManagedStaff(User $user, int $outletId): bool
    {
        return $user->outlet_id !== null
            && (int) $user->outlet_id === $outletId
            && ! $user->hasRole(Role::Admin->value);
    }

    private function normalizeInput(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }

        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim((string) $request->input('name'))]);
        }

        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => trim((string) $request->input('phone'))]);
        }
    }
}
