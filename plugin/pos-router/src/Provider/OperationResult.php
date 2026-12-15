<?php

declare(strict_types=1);

namespace PosRouter\Provider;

/** Çekim veya iade sonucu. Üçüncü ihtimal önemli: sonuç bilinmiyor olabilir. */
final readonly class OperationResult
{
    private function __construct(
        public Outcome $outcome,
        public ?string $reason = null,
    ) {
    }

    public static function approved(): self
    {
        return new self(Outcome::Approved);
    }

    public static function declined(string $reason): self
    {
        return new self(Outcome::Declined, $reason);
    }

    public static function unknown(string $reason): self
    {
        return new self(Outcome::Unknown, $reason);
    }
}
