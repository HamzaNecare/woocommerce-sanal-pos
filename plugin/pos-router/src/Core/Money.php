<?php

declare(strict_types=1);

namespace PosRouter\Core;

use InvalidArgumentException;

/**
 * Para tutarı. Kuruş cinsinden tam sayı tutulur, float ile hesap yapılmaz.
 */
final readonly class Money
{
    public function __construct(
        public int $minor,
        public string $currency = 'TRY',
    ) {
        if ($minor < 0) {
            throw new InvalidArgumentException('Tutar negatif olamaz.');
        }
    }

    /** "1234.5" veya "1234.50" biçimindeki tutarı okur. */
    public static function fromDecimal(string $amount, string $currency = 'TRY'): self
    {
        if (!preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $amount, $m)) {
            throw new InvalidArgumentException("Geçersiz tutar: {$amount}");
        }

        return new self((int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0'), $currency);
    }

    public function plus(self $other): self
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException('Farklı para birimleri toplanamaz.');
        }

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    /**
     * Tutarı taksitlere böler. Kalan kuruşlar ilk taksitlere eklenir, toplam hiç değişmez.
     *
     * @return list<self>
     */
    public function split(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidArgumentException('Taksit sayısı en az 1 olmalı.');
        }

        $base = intdiv($this->minor, $parts);
        $remainder = $this->minor % $parts;

        $result = [];
        for ($i = 0; $i < $parts; $i++) {
            $result[] = new self($base + ($i < $remainder ? 1 : 0), $this->currency);
        }

        return $result;
    }

    /** "1234.50" */
    public function toDecimal(): string
    {
        return sprintf('%d.%02d', intdiv($this->minor, 100), $this->minor % 100);
    }

    public function format(): string
    {
        return number_format(intdiv($this->minor, 100), 0, ',', '.')
            . ',' . str_pad((string) ($this->minor % 100), 2, '0', STR_PAD_LEFT)
            . ' ' . ($this->currency === 'TRY' ? 'TL' : $this->currency);
    }
}
