<?php

declare(strict_types=1);

namespace PosRouter\Provider;

use PosRouter\Core\Customer;
use PosRouter\Core\Money;

final readonly class SessionRequest
{
    public function __construct(
        public string $attemptId,
        public string $orderId,
        public Money $amount,
        public int $installments,
        public string $callbackUrl,
        public Customer $customer,
    ) {
    }
}
