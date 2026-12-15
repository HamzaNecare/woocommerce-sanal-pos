<?php

declare(strict_types=1);

namespace PosRouter\Provider;

enum PaymentStatus: string
{
    case Created = 'created';
    case Authenticated = 'authenticated';
    case Captured = 'captured';
    case Declined = 'declined';

    /** Bankaya ulaşılamadı ya da yanıt anlaşılamadı. */
    case Unknown = 'unknown';
}
