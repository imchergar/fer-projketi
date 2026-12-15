<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects internal/operator-facing surfaces (Swagger UI, the admin
 * dashboard) with plain HTTP Basic Auth. Deliberately independent of
 * Sanctum/the users table: these aren't CRM customer accounts, they're a
 * single shared operator credential - the same reason you wouldn't model
 * "the person holding the API docs password" as a row in your customers
 * table. Credentials default to admin/admin for local testing and are
 * configurable via ADMIN_BASIC_USER / ADMIN_BASIC_PASSWORD.
 */
class EnsureBasicAdminAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = config('admin.basic_auth.username');
        $password = config('admin.basic_auth.password');

        if ($request->getUser() === $user && $request->getPassword() === $password) {
            return $next($request);
        }

        return response('Unauthorized.', 401, ['WWW-Authenticate' => 'Basic realm="Admin"']);
    }
}
