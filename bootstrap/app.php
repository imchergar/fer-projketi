<?php

use App\Http\Middleware\EnsureBasicAdminAuth;
use App\Http\Middleware\EnsureMinimumRole;
use App\Http\Middleware\EnsureSwaggerBasicAuth;
use App\Http\Middleware\LogApiRequests;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The framework's own ApplicationBuilder::withMiddleware() always
        // pre-registers `redirectGuestsTo(fn () => route('login'))` before
        // this callback runs. This app is a pure JSON API with no "login"
        // route to redirect to, so that default must be overridden here -
        // otherwise building the AuthenticationException for an
        // unauthenticated request crashes outright (route('login') throws
        // RouteNotFoundException while the exception's own redirect target
        // is being resolved, before our render() callback below ever sees
        // an AuthenticationException to handle).
        $middleware->redirectGuestsTo(fn () => null);

        // 'admin.basic' guards module admin panels against a real
        // CRM user's role (see EnsureBasicAdminAuth). 'swagger.basic'
        // guards the API docs with a single shared credential instead
        // (see EnsureSwaggerBasicAuth) - read-only reference material, not
        // an operator surface, so it doesn't need to be tied to a specific
        // person. 'role' is the generic "outrank this or get a 403" check
        // (see EnsureMinimumRole) - usable after either admin.basic or
        // auth:sanctum, since both populate $request->user().
        $middleware->alias([
            'admin.basic' => EnsureBasicAdminAuth::class,
            'swagger.basic' => EnsureSwaggerBasicAuth::class,
            'role' => EnsureMinimumRole::class,
        ]);

        // Every API request/response gets recorded for the admin "Logovi"
        // view - see LogApiRequests. Applied to the api group only, not
        // web, so SPA/admin page loads themselves aren't logged as if they
        // were API calls. Prepended (not appended): it has to wrap the
        // WHOLE group - including route model binding substitution and
        // rate limiting - or a request that never reaches a controller
        // (e.g. a 404 from a bad id in the URL) would never get logged at
        // all. See LogApiRequests's own docblock for the full story.
        $middleware->api(prepend: [LogApiRequests::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every /api route is JSON-only, whatever Accept header the client
        // sent. Without this, a validation error or a failed login from a
        // client that doesn't ask for JSON (plain curl) is a 302 redirect.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // Belt and braces: even with the above in place, Laravel's default
        // unauthenticated() handler still falls back to route('login') for
        // any request that doesn't explicitly ask for JSON (e.g. a bare
        // browser navigation with no Accept header). Rendering this
        // unconditionally ourselves is correct here since every route in
        // this app is an API route.
        $exceptions->render(fn (AuthenticationException $e) => response()->json(
            ['message' => $e->getMessage()],
            401,
        ));

        // Without this, a throttled request (login/register - see
        // RateLimiter::for() in AppServiceProvider) falls through to
        // Laravel's default handler, which - with APP_DEBUG=true, the
        // normal local setting - renders the hardcoded English "Too Many
        // Attempts." plus a full stack trace and server file paths
        // straight into the JSON response. Verified live before this fix.
        // A 429 is routine, expected behavior, not a bug to debug, so it
        // gets the same clean treatment as AuthenticationException above:
        // a plain, Croatian, trace-free message, with Retry-After kept so
        // a client still knows when to try again.
        $exceptions->render(fn (ThrottleRequestsException $e) => response()->json(
            ['message' => 'Previše pokušaja. Pokušajte ponovno kasnije.'],
            429,
            $e->getHeaders(),
        ));

        // The same "renders as a full HTML page instead of JSON" problem
        // as AuthenticationException/ThrottleRequestsException above, for
        // 404/405 - Laravel decides whether a request "expects JSON" by
        // inspecting the Accept header (application/json or an XHR
        // header), not by which route matched. A client that sends
        // `Accept: */*` (e.g. Swagger's own "Try it out", or plain curl
        // without an explicit header) gets Laravel's styled HTML error
        // page for a 404 on a ticket code or event id that doesn't exist
        // - reproduced live with exactly that request. Every route this
        // app serves under /api is JSON-only, so force it here instead of
        // relying on what the caller happened to send.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json(['message' => 'Traženi resurs nije pronađen.'], 404);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json(['message' => 'Ova metoda nije dopuštena za ovu rutu.'], 405);
        });

        // Catch-all for any other abort()/abort_unless()/abort_if() call -
        // e.g. a controller's abort_unless(..., 403, '...').
        // Registered last (and type-hinted on the common base class) so
        // the two more specific handlers above still take the 404/405
        // cases first; this only ever runs for a status code neither of
        // them cover. Without it, a plain abort(403) with no handler of
        // its own falls through to Laravel's default behaviour, which -
        // with APP_DEBUG=true - renders a full stack trace and server
        // file paths straight into the JSON response, the exact leak
        // already fixed above for 404/405/429 specifically.
        $exceptions->render(function (HttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Zahtjev nije moguće obraditi.',
            ], $e->getStatusCode());
        });
    })->create();
