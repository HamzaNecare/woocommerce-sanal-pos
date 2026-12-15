<?php

declare(strict_types=1);

namespace PosRouter\Http;

use RuntimeException;

/** HTTP yanıtı alınamadı. İsteğin karşı tarafta işlenip işlenmediği bilinmez. */
final class TransportError extends RuntimeException
{
}
