<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Shared helper for tests exercising the operator surfaces (Swagger,
 * /admin/ticketing, the "role:operator"-gated ticket scan endpoint) - they
 * all authenticate with HTTP Basic Auth against a real CRM user's
 * email/password (see App\Http\Middleware\EnsureBasicAdminAuth), not a
 * static shared credential.
 */
trait CreatesAdminUsers
{
    /**
     * @return array{PHP_AUTH_USER: string, PHP_AUTH_PW: string}
     */
    private function basicAuthAs(UserRole $role): array
    {
        $user = User::factory()->create(['role' => $role, 'password' => bcrypt('password')]);

        return ['PHP_AUTH_USER' => $user->email, 'PHP_AUTH_PW' => 'password'];
    }
}
