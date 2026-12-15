<?php

declare(strict_types=1);

namespace PosRouter\Core;

use RuntimeException;

/** Bu kart ve taksit için uygun ya da ulaşılabilir bir sanal POS yok. */
final class NoProviderAvailable extends RuntimeException
{
}
