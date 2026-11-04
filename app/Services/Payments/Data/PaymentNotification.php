<?php

namespace App\Services\Payments\Data;

use App\Enums\PaymentStatus;
use Carbon\CarbonImmutable;

final readonly class PaymentNotification
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $providerOrderId,
        public ?string $providerTransactionId,
        public PaymentStatus $status,
        public int $amount,
        public ?CarbonImmutable $paidAt,
        public ?string $failureReason,
        public array $raw,
    ) {}

    /**
     * Kunci unik notifikasi untuk mencegah callback yang sama diproses dua kali ([10.4]).
     */
    public function eventKey(string $provider): string
    {
        return hash('sha256', implode('|', [
            $provider,
            $this->providerOrderId,
            $this->providerTransactionId ?? '',
            (string) ($this->raw['transaction_status'] ?? $this->status->value),
            (string) ($this->raw['status_code'] ?? ''),
            (string) ($this->raw['gross_amount'] ?? $this->amount),
        ]));
    }
}
