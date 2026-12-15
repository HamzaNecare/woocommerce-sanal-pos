<?php

declare(strict_types=1);

namespace PosRouter\Core;

use InvalidArgumentException;

/**
 * Taksit sayısı => komisyon oranı (baz puan) tablosu.
 * Yönetim panelinde "1=1.79, 3=2.50" biçiminde yazılır.
 */
final readonly class RateTable
{
    public const MAX_INSTALLMENTS = 12;

    /** @param array<int, int> $rates */
    public function __construct(private array $rates)
    {
        foreach ($rates as $installments => $basisPoints) {
            if ($installments < 1 || $installments > self::MAX_INSTALLMENTS) {
                throw new InvalidArgumentException("Geçersiz taksit sayısı: {$installments}");
            }
            if ($basisPoints < 0 || $basisPoints >= 10000) {
                throw new InvalidArgumentException("Geçersiz komisyon oranı: {$basisPoints}");
            }
        }
    }

    public static function parse(string $text): self
    {
        $rates = [];
        foreach (array_filter(array_map('trim', explode(',', $text)), static fn ($p) => $p !== '') as $pair) {
            if (!preg_match('/^(\d{1,2})\s*=\s*(\d{1,2})(?:\.(\d{1,2}))?$/', $pair, $m)) {
                throw new InvalidArgumentException("Oran tablosu okunamadı: \"{$pair}\"");
            }
            if (isset($rates[(int) $m[1]])) {
                throw new InvalidArgumentException("Aynı taksit iki kez yazılmış: {$m[1]}");
            }
            $rates[(int) $m[1]] = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');
        }

        return new self($rates);
    }

    public function rateFor(int $installments): ?int
    {
        return $this->rates[$installments] ?? null;
    }

    /** @return list<int> */
    public function installments(): array
    {
        $counts = array_keys($this->rates);
        sort($counts);

        return $counts;
    }
}
