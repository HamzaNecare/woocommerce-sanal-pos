<?php

declare(strict_types=1);

namespace PosRouter\Core;

use RuntimeException;

/** Sipariş ödenmiş ya da son çekimin sonucu belirsiz: yeni ödeme başlatılamaz. */
final class PaymentBlocked extends RuntimeException
{
}
