<?php

declare(strict_types=1);

namespace PosRouter\Provider;

enum Outcome
{
    case Approved;
    case Declined;
    case Unknown;
}
