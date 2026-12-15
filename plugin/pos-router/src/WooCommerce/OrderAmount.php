<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\Money;
use WC_Order;

final class OrderAmount
{
    public static function of(WC_Order $order): Money
    {
        return self::from($order->get_total(), $order->get_currency());
    }

    /** @param float|int|string $amount WooCommerce tutarları bazen float, bazen metin verir */
    public static function from(float|int|string $amount, string $currency): Money
    {
        return Money::fromDecimal(wc_format_decimal($amount, 2), $currency);
    }
}
