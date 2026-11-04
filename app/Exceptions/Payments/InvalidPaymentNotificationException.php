<?php

namespace App\Exceptions\Payments;

use RuntimeException;

class InvalidPaymentNotificationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }
}
