<?php

declare(strict_types=1);

namespace PosRouter\Core;

use PosRouter\Provider\PosProvider;

/**
 * Karta ve taksit sayısına göre hangi sanal POS'un kullanılacağını seçer.
 */
final readonly class Router
{
    /** @param list<PosProvider> $providers Panelde yazıldığı sırayla */
    public function __construct(private array $providers)
    {
    }

    /**
     * Uygun sanal POS'lar, en düşük komisyondan en yükseğe. Eşitlikte panel sırası korunur.
     *
     * @return list<PosProvider>
     */
    public function rank(Bin $bin, int $installments): array
    {
        $candidates = [];
        foreach ($this->providers as $provider) {
            $rate = $provider->config()->ratesFor($bin)->rateFor($installments);
            if ($rate !== null) {
                $candidates[] = ['rate' => $rate, 'provider' => $provider];
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $a['rate'] <=> $b['rate']);

        return array_column($candidates, 'provider');
    }

    /**
     * Bu kartla seçilebilecek bütün taksit sayıları.
     *
     * @return list<int>
     */
    public function installmentsFor(Bin $bin): array
    {
        $counts = [];
        foreach ($this->providers as $provider) {
            array_push($counts, ...$provider->config()->ratesFor($bin)->installments());
        }

        $counts = array_values(array_unique($counts));
        sort($counts);

        return $counts;
    }

    /**
     * Kart henüz bilinmezken (ürün sayfası) her taksidin hangi kartlarda geçerli olduğu.
     *
     * @return array<int, list<string>|null> Taksit sayısı => banka adları. Bütün kartlarda geçerliyse null.
     */
    public function cardsByInstallments(): array
    {
        $cards = [];
        foreach ($this->providers as $provider) {
            $config = $provider->config();
            foreach ($config->otherRates->installments() as $count) {
                $cards[$count] ??= [];
            }
            foreach ($config->ownBins === [] ? [] : $config->ownRates->installments() as $count) {
                $cards[$count][] = $config->label;
            }
        }
        foreach (array_keys($cards) as $count) {
            foreach ($this->providers as $provider) {
                if ($provider->config()->acceptsEveryCard($count)) {
                    $cards[$count] = null;
                }
            }
        }
        ksort($cards);

        return $cards;
    }

    public function provider(string $id): ?PosProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->config()->id === $id) {
                return $provider;
            }
        }

        return null;
    }
}
