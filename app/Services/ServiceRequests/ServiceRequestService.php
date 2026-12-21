<?php

namespace App\Services\ServiceRequests;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Events\ServiceRequested;
use App\Events\ServiceRequestUpdated;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menerima panggilan pelayan/bill dari QR dan mengelola kotak masuk staff
 * ([11.15], [11.16]).
 */
final class ServiceRequestService
{
    /**
     * @return array{request: ServiceRequest, duplicate: bool}
     */
    public function create(
        DiningTable $table,
        ServiceRequestType $type,
        ?string $notes = null,
    ): array {
        try {
            /** @var array{request: ServiceRequest, duplicate: bool} $result */
            $result = DB::transaction(function () use ($table, $type, $notes): array {
                /** @var DiningTable $lockedTable */
                $lockedTable = DiningTable::query()
                    ->whereKey($table->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedTable->is_active) {
                    abort(Response::HTTP_CONFLICT, 'Meja sedang tidak aktif.');
                }

                $session = $this->activeSessionFor($lockedTable);

                if ($type->requiresActiveSession() && $session === null) {
                    abort(Response::HTTP_CONFLICT, 'Tidak ada sesi aktif pada meja ini.');
                }

                if ($type === ServiceRequestType::RequestBill
                    && $session !== null
                    && ($session->payment_status === PaymentStatus::Paid || $session->isFullyPaid())) {
                    abort(Response::HTTP_CONFLICT, 'Tagihan meja ini sudah lunas.');
                }

                /** @var ServiceRequest|null $existing */
                $existing = ServiceRequest::query()
                    ->where('dining_table_id', $lockedTable->getKey())
                    ->where('type', $type->value)
                    ->where('status', ServiceRequestStatus::Pending->value)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $existing->forceFill([
                        'request_count' => (int) $existing->request_count + 1,
                        'notes' => $notes ?? $existing->notes,
                    ])->save();

                    return ['request' => $existing, 'duplicate' => true];
                }

                /** @var ServiceRequest $serviceRequest */
                $serviceRequest = ServiceRequest::query()->create([
                    'outlet_id' => $lockedTable->outlet_id,
                    'dining_table_id' => $lockedTable->getKey(),
                    'order_id' => $session?->getKey(),
                    'type' => $type,
                    'status' => ServiceRequestStatus::Pending,
                    'notes' => $notes,
                    'request_count' => 1,
                ]);

                return ['request' => $serviceRequest, 'duplicate' => false];
            });
        } catch (UniqueConstraintViolationException $exception) {
            /** @var ServiceRequest|null $existing */
            $existing = ServiceRequest::query()
                ->where('dining_table_id', $table->getKey())
                ->where('type', $type->value)
                ->where('status', ServiceRequestStatus::Pending->value)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            $result = ['request' => $existing, 'duplicate' => true];
        }

        /** @var ServiceRequest $serviceRequest */
        $serviceRequest = $result['request']->load(['diningTable', 'order', 'handledBy']);

        if (! $result['duplicate']) {
            event(new ServiceRequested($serviceRequest));
        }

        return ['request' => $serviceRequest, 'duplicate' => $result['duplicate']];
    }

    public function update(
        ServiceRequest $serviceRequest,
        User $handledBy,
        ServiceRequestStatus $status,
        ?string $resolutionNotes = null,
    ): ServiceRequest {
        if (! $status->isTerminal()) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Status permintaan hanya dapat diselesaikan atau dibatalkan.');
        }

        /** @var array{request: ServiceRequest, previous: ServiceRequestStatus} $result */
        $result = DB::transaction(function () use (
            $serviceRequest,
            $handledBy,
            $status,
            $resolutionNotes,
        ): array {
            /** @var ServiceRequest $locked */
            $locked = ServiceRequest::query()
                ->whereKey($serviceRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->status->isPending()) {
                abort(Response::HTTP_CONFLICT, 'Permintaan ini sudah ditangani.');
            }

            $previous = $locked->status;

            $locked->forceFill([
                'status' => $status,
                'handled_by' => $handledBy->getKey(),
                'handled_at' => now(),
                'resolution_notes' => $resolutionNotes,
            ])->save();

            return ['request' => $locked, 'previous' => $previous];
        });

        /** @var ServiceRequest $updated */
        $updated = $result['request']->load(['diningTable', 'order', 'handledBy']);

        event(new ServiceRequestUpdated($updated, $result['previous']));

        return $updated;
    }

    public function cancelPendingForTable(
        DiningTable $table,
        User $handledBy,
        string $reason,
    ): int {
        /** @var Collection<int, ServiceRequest> $requests */
        $requests = ServiceRequest::query()
            ->where('dining_table_id', $table->getKey())
            ->where('status', ServiceRequestStatus::Pending->value)
            ->get();

        foreach ($requests as $serviceRequest) {
            $this->update(
                $serviceRequest,
                $handledBy,
                ServiceRequestStatus::Cancelled,
                $reason,
            );
        }

        return $requests->count();
    }

    private function activeSessionFor(DiningTable $table): ?Order
    {
        /** @var Order|null $direct */
        $direct = $table->activeOrder()->lockForUpdate()->first();

        if ($direct !== null || $table->table_group_id === null) {
            return $direct;
        }

        /** @var Order|null $groupSession */
        $groupSession = Order::query()
            ->where('table_group_id', $table->table_group_id)
            ->whereIn('status', OrderStatus::activeValues())
            ->lockForUpdate()
            ->first();

        return $groupSession;
    }
}
