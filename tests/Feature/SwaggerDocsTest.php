<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The OpenAPI docs (Swagger UI + raw spec) are operator-facing, same as the
 * Ticketing admin dashboard - protected by the same HTTP Basic Auth, not
 * publicly published. See config/l5-swagger.php middleware config.
 */
class SwaggerDocsTest extends TestCase
{
    public function test_the_swagger_ui_requires_basic_auth(): void
    {
        $this->get('/api/documentation')->assertUnauthorized();
    }

    public function test_the_raw_openapi_spec_requires_basic_auth(): void
    {
        $this->get('/docs')->assertUnauthorized();
    }

    public function test_the_swagger_ui_is_reachable_with_the_configured_credentials(): void
    {
        $this->withServerVariables(['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'admin'])
            ->get('/api/documentation')
            ->assertOk();
    }
}
