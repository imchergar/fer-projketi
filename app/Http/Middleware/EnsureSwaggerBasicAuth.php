<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects the Swagger/OpenAPI docs (UI + raw spec) with a single shared
 * HTTP Basic Auth credential - deliberately NOT the per-CRM-user role
 * check that guards the admin panel (see EnsureBasicAdminAuth). API docs
 * are read-only reference material, not an operator surface where actions
 * need to be attributable to a specific person, so a simple shared
 * password that's easy to hand out and change via env
 * (SWAGGER_BASIC_USER / SWAGGER_BASIC_PASSWORD, config/swagger_auth.php)
 * is the right amount of friction here.
 */
class EnsureSwaggerBasicAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = config('swagger_auth.basic_auth.username');
        $password = config('swagger_auth.basic_auth.password');

        if ($request->getUser() === $user && $request->getPassword() === $password) {
            return $next($request);
        }

        return response('Unauthorized.', 401, ['WWW-Authenticate' => 'Basic realm="Swagger"']);
    }
}
