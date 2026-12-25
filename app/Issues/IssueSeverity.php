<?php

declare(strict_types=1);

namespace App\Issues;

enum IssueSeverity: string
{
    case Critical = 'critical';
    case Warning = 'warning';
    case Info = 'info';
}
