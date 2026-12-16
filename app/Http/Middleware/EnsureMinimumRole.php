<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generic "does the current user outrank this?" gate - reusable regardless
 * of how $request->user() got populated (Sanctum's auth:sanctum guard, or
 * EnsureBasicAdminAuth's manual resolver for the operator surfaces). Usage:
 * ->middleware('role:operator'). Always layered on top of an auth
 * middleware, never a replacement for one - a request with no user at all
 * is rejected the same as one with too low a role.
 */
class EnsureMinimumRole
{
    public function handle(Request $request, Closure $next, string $minimum): Response
    {
        $user = $request->user();

        if (! $user || ! $user->hasRole(UserRole::from($minimum))) {
            return response()->json([
                'message' => "Ova radnja traži ulogu '{$minimum}' ili višu.",
            ], 403);
        }

        return $next($request);
    }
}
