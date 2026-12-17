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
    /**
     * A syntactically valid bcrypt hash that matches no real password.
     * Used as the comparison target when no user is found, so
     * Hash::check() still does its usual ~100ms of work either way -
     * without this, a request for an email that doesn't exist returns in
     * a few milliseconds while a request for a real email takes the full
     * bcrypt cost, and that timing difference alone lets an attacker
     * enumerate which emails have CRM accounts without ever guessing a
     * password. Verified live: unknown email ~10ms, real email ~180ms,
     * consistently, before this fix.
     */
    private const DUMMY_HASH = '$2y$12$C6UzMDM.H6dfI/f/IKcEeOopenMjHH8HmTD9ycxM5rrFkHsKKJq0y';

    public function handle(Request $request, Closure $next): Response
    {
        $email = $request->getUser();
        $password = $request->getPassword();

        $user = $email ? User::where('email', $email)->first() : null;

        $passwordMatches = $password !== null && Hash::check($password, $user->password ?? self::DUMMY_HASH);

        if (! $user || ! $passwordMatches || ! $user->hasRole(UserRole::Support)) {
            return response('Unauthorized.', 401, ['WWW-Authenticate' => 'Basic realm="Admin"']);
        }

        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
