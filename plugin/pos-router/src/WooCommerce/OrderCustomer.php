<?php

declare(strict_types=1);

namespace PosRouter\WooCommerce;

use PosRouter\Core\Address;
use PosRouter\Core\Customer;
use WC_Order;

final class OrderCustomer
{
    public static function of(WC_Order $order): Customer
    {
        return new Customer(
            $order->get_billing_first_name(),
            $order->get_billing_last_name(),
            $order->get_billing_email(),
            self::address($order, 'billing'),
            $order->has_shipping_address() ? self::address($order, 'shipping') : null,
        );
    }

    /** @param 'billing'|'shipping' $type */
    private static function address(WC_Order $order, string $type): Address
    {
        $address = $order->get_address($type);

        return new Address(
            trim("{$address['first_name']} {$address['last_name']}"),
            trim("{$address['address_1']} {$address['address_2']}"),
            $address['city'],
            $address['country'],
            $address['postcode'],
        );
    }
}
