<?php

declare(strict_types=1);

namespace PosRouter\Core;

use RuntimeException;

/** Banka dönüşünün imzası geçersiz ya da bilgileri siparişle uyuşmuyor. */
final class InvalidCallback extends RuntimeException
{
}
