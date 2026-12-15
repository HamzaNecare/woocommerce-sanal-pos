<?php

declare(strict_types=1);

namespace PosRouter\Provider;

/** Bankada açılan ödeme oturumu. */
final readonly class Session
{
    public function __construct(
        /** Bankanın dönüşte geri göndereceği oturum kimliği */
        public string $reference,
        public string $url,
        /**
         * true:  müşteri kartını bankanın kendi sayfasında girer, oraya yönlendirilir.
         * false: mağazadaki kart formu doğrudan bu adrese gönderilir.
         */
        public bool $hosted,
    ) {
    }
}
