<?php

namespace App\Services\Payments\Data;

use App\Models\Payment;

final readonly class PaymentWebhookResult
{
    public function __construct(
        public Payment $payment,
        public bool $duplicate,
        public bool $changed,
    ) {}
}
