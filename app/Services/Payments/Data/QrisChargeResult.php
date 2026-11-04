<?php

namespace App\Services\Payments\Data;

use Carbon\CarbonImmutable;

final readonly class QrisChargeResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $providerOrderId,
        public ?string $qrString,
        public ?string $qrUrl,
        public ?CarbonImmutable $expiresAt,
        public array $raw,
    ) {}
}
