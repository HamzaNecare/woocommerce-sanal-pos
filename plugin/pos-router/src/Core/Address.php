<?php

declare(strict_types=1);

namespace PosRouter\Core;

final readonly class Address
{
    public function __construct(
        public string $name,
        public string $line,
        public string $city,
        public string $country,
        public string $zipCode,
    ) {
    }
}
