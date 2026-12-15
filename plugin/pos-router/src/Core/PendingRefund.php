<?php

declare(strict_types=1);

namespace PosRouter\Core;

/**
 * Sonucu henüz bilinmeyen iade. Anahtar saklanır ki tekrar denendiğinde
 * banka bunun aynı iade olduğunu anlasın.
 */
final readonly class PendingRefund
{
    public function __construct(
        public string $key,
        public int $minor,
    ) {
    }
}
