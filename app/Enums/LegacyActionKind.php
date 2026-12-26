<?php

declare(strict_types=1);

namespace App\Enums;

enum LegacyActionKind
{
    case Accepted;
    case Html;
    case Redirect;
}
