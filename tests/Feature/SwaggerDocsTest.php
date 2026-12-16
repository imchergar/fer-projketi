<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesAdminUsers;
use Tests\TestCase;

/**
 * The OpenAPI docs (Swagger UI + raw spec) are operator-facing, same as the
 * Ticketing admin dashboard - protected by the same HTTP Basic Auth,
 * checked against a real CRM user (role "support" or above), not publicly
 * published. See config/l5-swagger.php middleware config.
 */
class SwaggerDocsTest extends TestCase
{
    use CreatesAdminUsers, RefreshDatabase;

    public function test_the_swagger_ui_requires_basic_auth(): void
    {
        $this->get('/api/documentation')->assertUnauthorized();
    }

    public function test_the_raw_openapi_spec_requires_basic_auth(): void
    {
        $this->get('/docs')->assertUnauthorized();
    }

    public function test_the_swagger_ui_is_reachable_by_a_support_user(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/api/documentation')
            ->assertOk();
    }

    public function test_a_plain_customer_cannot_reach_the_swagger_ui(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::User))
            ->get('/api/documentation')
            ->assertUnauthorized();
    }
}
