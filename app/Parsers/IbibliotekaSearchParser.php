<?php

declare(strict_types=1);

namespace App\Parsers;

use App\DTO\ParsedListing;

interface IbibliotekaSearchParser
{
    public static function parseSearchResponse(string $content): ParsedListing;
}
