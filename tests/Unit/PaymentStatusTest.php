<?php

use App\Enums\PaymentStatus;

it('allows only the documented payment status transitions ([10.5])', function () {
    expect(PaymentStatus::Unpaid->canTransitionTo(PaymentStatus::Pending))->toBeTrue()
        ->and(PaymentStatus::Pending->canTransitionTo(PaymentStatus::Paid))->toBeTrue()
        ->and(PaymentStatus::Pending->canTransitionTo(PaymentStatus::Failed))->toBeTrue()
        ->and(PaymentStatus::Failed->canTransitionTo(PaymentStatus::Pending))->toBeTrue()
        ->and(PaymentStatus::Failed->canTransitionTo(PaymentStatus::Paid))->toBeTrue()
        ->and(PaymentStatus::Paid->canTransitionTo(PaymentStatus::Refunded))->toBeTrue()
        ->and(PaymentStatus::Paid->canTransitionTo(PaymentStatus::Failed))->toBeFalse()
        ->and(PaymentStatus::Refunded->canTransitionTo(PaymentStatus::Paid))->toBeFalse()
        ->and(PaymentStatus::Unpaid->canTransitionTo(PaymentStatus::Paid))->toBeFalse();
});
