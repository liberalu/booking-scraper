<?php

declare(strict_types=1);

namespace App\Parsers;

use App\DTO\ParsedListing;

interface LupaSearchParser
{
    public static function parseLupasearchResponse(string $content): ParsedListing;
}
