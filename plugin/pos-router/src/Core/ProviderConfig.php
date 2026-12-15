<?php

declare(strict_types=1);

namespace PosRouter\Core;

use SensitiveParameter;

/** Bir sanal POS'un mağazadaki ayarları. */
final readonly class ProviderConfig
{
    /** @param list<string> $ownBins Bankanın kendi kartlarının BIN önekleri */
    public function __construct(
        public string $id,
        public string $label,
        public string $baseUrl,
        public string $merchantId,
        #[SensitiveParameter] public string $secret,
        public array $ownBins,
        public RateTable $ownRates,
        public RateTable $otherRates,
    ) {
    }

    /** Bu taksit, hangi bankanın olduğuna bakılmadan bütün kartlarda yapılabilir mi? */
    public function acceptsEveryCard(int $installments): bool
    {
        return $this->otherRates->rateFor($installments) !== null
            && ($this->ownBins === [] || $this->ownRates->rateFor($installments) !== null);
    }

    /** Taksit genelde yalnızca bankanın kendi kartına yapılır, bu yüzden iki ayrı tablo var. */
    public function ratesFor(Bin $bin): RateTable
    {
        return $bin->matchesAny($this->ownBins) ? $this->ownRates : $this->otherRates;
    }
}
