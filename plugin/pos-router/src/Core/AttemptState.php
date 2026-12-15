<?php

declare(strict_types=1);

namespace PosRouter\Core;

enum AttemptState: string
{
    /** Banka oturumu açıldı, müşteri 3D Secure adımında. Para hareketi yok. */
    case Started = 'started';

    /** Çekim isteği gönderildi, yanıt henüz işlenmedi. */
    case Capturing = 'capturing';

    /** Çekim isteğinin sonucu bilinmiyor (zaman aşımı, 5xx). Para çekilmiş olabilir. */
    case Unknown = 'unknown';

    case Captured = 'captured';
    case Declined = 'declined';

    /** Bu durumda yeni bir ödeme başlatmak müşteriden iki kez para çekebilir. */
    public function blocksNewAttempt(): bool
    {
        return match ($this) {
            self::Capturing, self::Unknown, self::Captured => true,
            self::Started, self::Declined => false,
        };
    }
}
