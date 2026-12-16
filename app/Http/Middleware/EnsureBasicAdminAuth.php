<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects the operator-facing surfaces (Swagger UI, the Ticketing admin
 * dashboard) with HTTP Basic Auth - but checked against a real CRM user's
 * email/password, not a single shared credential. Logging into one of
 * these surfaces now means proving you *are* a specific person with an
 * elevated role, not just "whoever was handed the one admin password" -
 * every admin action is attributable to an actual user.
 *
 * Any role above the baseline "user" may open these surfaces at all
 * (Support and up); individual routes layer a stricter minimum on top via
 * EnsureMinimumRole (e.g. ->middleware('role:operator') on destructive
 * order actions). The matched user is bound onto the request via
 * setUserResolver(), so $request->user() works afterwards exactly like it
 * does under the Sanctum guard - EnsureMinimumRole doesn't need to know or
 * care which of the two authenticated it.
 */
class EnsureBasicAdminAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $email = $request->getUser();
        $password = $request->getPassword();

        $user = $email ? User::where('email', $email)->first() : null;

        if (! $user || ! $password || ! Hash::check($password, $user->password) || ! $user->hasRole(UserRole::Support)) {
            return response('Unauthorized.', 401, ['WWW-Authenticate' => 'Basic realm="Admin"']);
        }

        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
