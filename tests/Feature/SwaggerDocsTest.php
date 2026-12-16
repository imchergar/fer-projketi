<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The OpenAPI docs (Swagger UI + raw spec) are protected by a single
 * shared HTTP Basic Auth credential (admin/admin by default, configurable
 * via SWAGGER_BASIC_USER / SWAGGER_BASIC_PASSWORD) - deliberately NOT the
 * per-CRM-user role check the admin panel uses (see AdminTest): docs are
 * read-only reference material, not an operator action surface. See
 * config/l5-swagger.php middleware config and EnsureSwaggerBasicAuth.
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

    public function test_the_swagger_ui_rejects_wrong_credentials(): void
    {
        $this->withServerVariables(['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'wrong-password'])
            ->get('/api/documentation')
            ->assertUnauthorized();
    }

    public function test_the_swagger_ui_is_reachable_with_the_configured_credentials(): void
    {
        $this->withServerVariables(['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'admin'])
            ->get('/api/documentation')
            ->assertOk();
    }
}
