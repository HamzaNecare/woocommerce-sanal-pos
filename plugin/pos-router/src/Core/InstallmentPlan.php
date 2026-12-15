<?php

declare(strict_types=1);

namespace PosRouter\Core;

/** Müşterinin seçtiği taksit ve bunun için ödeyeceği tutar. */
final readonly class InstallmentPlan
{
    public function __construct(
        public Money $orderTotal,
        public int $installments,
        /** Sipariş tutarına eklenen vade farkı, yoksa sıfır */
        public Money $surcharge,
    ) {
    }

    /** Karttan çekilecek toplam */
    public function total(): Money
    {
        return $this->orderTotal->plus($this->surcharge);
    }

    /** Aylık tutar. Kalan kuruşlar ilk taksitlere eklendiği için bu en yüksek olanıdır. */
    public function monthly(): Money
    {
        return $this->total()->split($this->installments)[0];
    }
}
