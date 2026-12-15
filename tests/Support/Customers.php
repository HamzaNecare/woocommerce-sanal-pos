<?php

declare(strict_types=1);

namespace PosRouter\Tests\Support;

use PosRouter\Core\Address;
use PosRouter\Core\Customer;

final class Customers
{
    public static function sample(bool $shipped = false): Customer
    {
        $address = new Address('Deniz Örnek', 'Deneme Mah. 1. Sok. No: 2', 'Antalya', 'TR', '07000');

        return new Customer('Deniz', 'Örnek', 'musteri@example.com', $address, $shipped ? $address : null);
    }
}
