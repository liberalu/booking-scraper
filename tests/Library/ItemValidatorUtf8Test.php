<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\ItemValidator;
use PHPUnit\Framework\TestCase;

final class ItemValidatorUtf8Test extends TestCase
{
    /**
     * PostgreSQL rejects a row with one invalid byte, and the whole book then
     * silently stops being persisted (23 vaga books were stale for two months).
     * The boundary scrubs invalid sequences instead of letting them through.
     */
    public function testInvalidUtf8IsScrubbedAtTheBoundary(): void
    {
        $validated = ItemValidator::apply(
            [
                'title' => "Milijonieriaus u\xc5\xbera\xc5\xa1ai",
                'description' => "jus:\n\n\xb7 8 paprastus",
                'properties' => [
                    'cover_type' => "Mink\xb0tas",
                ],
            ],
            'https://vaga.lt/milijonieriaus-uzrasai',
        );

        $item = $validated->fields;
        self::assertNull($validated->rejection);
        self::assertIsString($item['description']);
        self::assertTrue(mb_check_encoding($item['description'], 'UTF-8'));
        self::assertIsArray($item['properties']);
        self::assertIsString($item['properties']['cover_type']);
        self::assertTrue(mb_check_encoding($item['properties']['cover_type'], 'UTF-8'));
        self::assertSame('Milijonieriaus užrašai', $item['title']);
        self::assertStringContainsString('8 paprastus', $item['description']);
    }
}
