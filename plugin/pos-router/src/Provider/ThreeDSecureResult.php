<?php

declare(strict_types=1);

namespace PosRouter\Provider;

use PosRouter\Core\Money;

/**
 * Müşterinin bankadaki adımının sonucu. Başarısız sonuçlarda banka bütün alanları vermeyebilir,
 * bu yüzden tutar ve sipariş boş olabilir.
 */
final readonly class ThreeDSecureResult
{
    public function __construct(
        public string $reference,
        public bool $authenticated,
        public ?string $reason = null,
        public ?string $paymentId = null,
        public ?string $orderId = null,
        public ?Money $amount = null,
        public ?int $installments = null,
        /** Kart limitinden tutar bloke edildi mi? Çekim yapılmayacaksa serbest bırakılmalı. */
        public bool $fundsHeld = false,
    ) {
    }
}
