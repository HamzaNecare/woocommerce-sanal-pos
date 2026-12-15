<?php

declare(strict_types=1);

namespace PosRouter\Core;

use InvalidArgumentException;

/**
 * Müşteriye yansıtılan vade farkı oranları.
 *
 * Oran bankaya değil yalnızca taksit sayısına bağlıdır. Böylece ödeme sırasında başka bankaya
 * geçilse bile müşteri kendisine gösterilen tutarı öder.
 */
final readonly class SurchargeTable
{
    private function __construct(private RateTable $rates)
    {
    }

    /** "6=5.00, 9=7.50". Yazılmayan taksitler vade farksızdır. */
    public static function parse(string $text): self
    {
        $rates = RateTable::parse($text);
        if ($rates->rateFor(1) !== null) {
            throw new InvalidArgumentException('Tek çekime vade farkı eklenemez.');
        }

        return new self($rates);
    }

    public function plan(Money $orderTotal, int $installments): InstallmentPlan
    {
        $basisPoints = $this->rates->rateFor($installments) ?? 0;

        return new InstallmentPlan(
            $orderTotal,
            $installments,
            new Money(intdiv($orderTotal->minor * $basisPoints + 5000, 10000), $orderTotal->currency),
        );
    }
}
