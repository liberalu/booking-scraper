<?php

declare(strict_types=1);

namespace Tests\Feature;

use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class DashboardAuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dashboard.authentication_disabled' => false,
            'dashboard.username' => 'operator',
            'dashboard.password' => 'secret',
        ]);
    }

    public function testMissingCredentialsFailClosed(): void
    {
        config([
            'dashboard.username' => null,
            'dashboard.password' => null,
        ]);

        $this->getJson('/api/overview')
            ->assertServiceUnavailable()
            ->assertExactJson([
                'detail' => 'Dashboard authentication is not configured',
            ]);
    }

    public function testAuthenticationCanOnlyBeDisabledExplicitly(): void
    {
        config([
            'dashboard.authentication_disabled' => true,
            'dashboard.username' => null,
            'dashboard.password' => null,
        ]);

        $this->get('/validation')->assertMovedPermanently();
    }

    public function testApiRequestsRequireCredentials(): void
    {
        $this->getJson('/api/overview')
            ->assertStatus(Response::HTTP_UNAUTHORIZED)
            ->assertHeader('WWW-Authenticate')
            ->assertExactJson([
                'detail' => 'Authentication required',
            ]);
    }

    public function testWebRequestsRequireCredentials(): void
    {
        $this->get('/validation')
            ->assertStatus(Response::HTTP_UNAUTHORIZED)
            ->assertHeader('WWW-Authenticate');
    }

    public function testValidCredentialsReachTheRoute(): void
    {
        $credentials = base64_encode('operator:secret');

        $this->withHeader('Authorization', "Basic {$credentials}")
            ->get('/validation')
            ->assertMovedPermanently()
            ->assertRedirect('/issues');
    }
}
