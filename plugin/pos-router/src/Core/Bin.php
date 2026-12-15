<?php

declare(strict_types=1);

namespace PosRouter\Core;

use InvalidArgumentException;

/**
 * Kartın ilk 8 hanesi. Mağaza sunucusunun gördüğü tek kart bilgisi budur.
 */
final readonly class Bin
{
    public function __construct(public string $value)
    {
        if (!preg_match('/^\d{8}$/', $value)) {
            throw new InvalidArgumentException('BIN tam 8 rakam olmalı.');
        }
    }

    /** @param list<string> $prefixes */
    public function matchesAny(array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($this->value, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
