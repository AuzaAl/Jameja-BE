<?php

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Enums\ShiftStatus;
use App\Http\Resources\ShiftResource;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Services\Audit\SensitiveActionLogger;
use App\Services\Auth\SupervisorStepUp;
use App\Services\Shifts\ShiftService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class ShiftController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'status' => ['sometimes', Rule::enum(ShiftStatus::class)],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $from = isset($validated['from'])
            ? Carbon::parse((string) $validated['from'])->startOfDay()
            : null;
        $to = isset($validated['to'])
            ? Carbon::parse((string) $validated['to'])->endOfDay()
            : null;
        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 50;

        $shifts = Shift::query()
            ->where('outlet_id', $outletId)
            ->with(['openedBy', 'closedBy'])
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', (string) $validated['status']),
            )
            ->when($from !== null, fn ($query) => $query->where('opened_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('opened_at', '<=', $to))
            ->latest('opened_at')
            ->latest('id')
            ->limit($perPage)
            ->get();

        return ApiResponse::success(
            ShiftResource::collection($shifts),
            'Daftar shift kasir.',
        );
    }

    public function active(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $shift = Shift::query()
            ->where('outlet_id', $outletId)
            ->where('status', ShiftStatus::Open->value)
            ->with(['openedBy', 'closedBy'])
            ->latest('opened_at')
            ->first();

        return ApiResponse::success(
            $shift !== null ? new ShiftResource($shift) : null,
            $shift !== null ? 'Shift kasir yang sedang terbuka.' : 'Tidak ada shift yang sedang terbuka.',
        );
    }

    public function show(
        Request $request,
        Shift $shift,
        OutletContext $outletContext,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $shift->outlet_id !== $outletId) {
            return ApiResponse::notFound('Shift tidak ditemukan pada outlet aktif.');
        }

        return ApiResponse::success(
            new ShiftResource($shift->load(['openedBy', 'closedBy'])),
            'Detail shift kasir.',
        );
    }

    public function open(
        Request $request,
        OutletContext $outletContext,
        ShiftService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'opening_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'opening_notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var Outlet $outlet */
        $outlet = Outlet::query()->findOrFail($outletId);

        /** @var User $user */
        $user = $request->user();

        $shift = $service->open(
            $outlet,
            $user,
            (int) $validated['opening_cash'],
            isset($validated['opening_notes']) ? (string) $validated['opening_notes'] : null,
        );

        return ApiResponse::created(
            new ShiftResource($shift),
            'Shift kasir berhasil dibuka.',
        );
    }

    public function close(
        Request $request,
        Shift $shift,
        OutletContext $outletContext,
        ShiftService $service,
        SupervisorStepUp $stepUp,
        SensitiveActionLogger $logger,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $shift->outlet_id !== $outletId) {
            return ApiResponse::notFound('Shift tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'counted_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'cash_breakdown' => ['nullable', 'array'],
            'cash_breakdown.*' => ['integer', 'min:0', 'max:100000'],
            'closing_notes' => ['nullable', 'string', 'max:500'],
            'step_up_token' => ['nullable', 'string', 'max:128'],
        ]);

        if (! $shift->isOpen()) {
            return ApiResponse::conflict('Shift ini sudah ditutup.');
        }

        /** @var User $user */
        $user = $request->user();

        /** @var array<mixed>|null $cashBreakdown */
        $cashBreakdown = isset($validated['cash_breakdown']) && is_array($validated['cash_breakdown'])
            ? $validated['cash_breakdown']
            : null;

        // Validate cash breakdown sum before consuming a single-use supervisor step-up token.
        $service->normalizeCashBreakdown($cashBreakdown, (int) $validated['counted_cash']);

        $authorization = $stepUp->authorize(
            $request,
            $user,
            $outletId,
            Permission::PaymentsProcess->value,
            isset($validated['step_up_token']) ? (string) $validated['step_up_token'] : null,
        );

        if (isset($authorization['error'])) {
            return $authorization['error'];
        }

        $approval = $authorization['approval'] ?? null;

        $closed = $service->close(
            $shift,
            $user,
            (int) $validated['counted_cash'],
            $cashBreakdown,
            isset($validated['closing_notes']) ? (string) $validated['closing_notes'] : null,
        );

        $auditProperties = [
            'shift_id' => $closed->getKey(),
            'outlet_id' => $closed->outlet_id,
            'expected_cash' => $closed->expected_cash,
            'counted_cash' => $closed->counted_cash,
            'cash_difference' => $closed->cash_difference,
            'action_type' => 'close_shift',
        ];

        if ($approval !== null) {
            $auditProperties['authorized_by_id'] = $approval['authorizer_id'];
            $auditProperties['authorized_by_name'] = $approval['authorizer_name'];
        }

        $logger->record(
            user: $user,
            action: 'close_shift',
            subject: $closed,
            description: sprintf('User "%s" menutup shift #%d.', $user->name, $closed->getKey()),
            properties: $auditProperties,
        );

        return ApiResponse::success(
            new ShiftResource($closed),
            'Shift kasir berhasil ditutup dan uang fisik telah direkonsiliasi.',
        );
    }

    public function report(
        Request $request,
        Shift $shift,
        OutletContext $outletContext,
        ShiftService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $shift->outlet_id !== $outletId) {
            return ApiResponse::notFound('Shift tidak ditemukan pada outlet aktif.');
        }

        return ApiResponse::success([
            'shift' => new ShiftResource($shift->load(['openedBy', 'closedBy'])),
            'summary' => $service->summary($shift),
        ], 'Laporan ringkasan shift kasir.');
    }
}
