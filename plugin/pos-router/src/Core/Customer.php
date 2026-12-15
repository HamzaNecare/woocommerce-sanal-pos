<?php

declare(strict_types=1);

namespace PosRouter\Core;

/** Bazı sanal POS'ların dolandırıcılık kontrolü için zorunlu tuttuğu alıcı bilgileri. */
final readonly class Customer
{
    public function __construct(
        public string $name,
        public string $surname,
        public string $email,
        public Address $billing,
        /** Siparişte kargolanacak ürün yoksa null */
        public ?Address $shipping = null,
    ) {
    }
}
