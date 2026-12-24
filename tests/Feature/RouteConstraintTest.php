<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class RouteConstraintTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'dashboard.authentication_disabled' => true,
        ]);
    }

    public function testNonNumericResourceIdIsAJson404(): void
    {
        $this->getJson('/api/books/not-a-number')
            ->assertNotFound()
            ->assertExactJson([
                'detail' => 'Not found',
            ]);
    }

    public function testUnknownApiRouteIsNotReportedAsAnUnportedPythonAction(): void
    {
        $response = $this->postJson('/api/no-such-action');

        $response->assertMethodNotAllowed();
        self::assertStringNotContainsString('Python dashboard', (string) $response->getContent());
    }
}
