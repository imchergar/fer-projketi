<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records every API request/response for the admin "Logovi" view (see
 * Ticketing's AdminController::logs(), via App\Services\ApiLogReader).
 * Writes to plain daily log files (config/logging.php: "api_requests" and
 * "payments" channels), not a database table - a busy server logging
 * every request as a DB row (full bodies included) turns that table into
 * the single fastest-growing, most write-contended table in the whole
 * database; a log file just grows on disk and rotates itself instead.
 *
 * Prepended (not appended) to the "api" middleware group (bootstrap/app.php)
 * so it wraps the whole group, binding substitution and rate limiting
 * included - appended, it used to sit INSIDE Laravel's own
 * SubstituteBindings middleware, so a bad id in the URL (route model
 * binding fails -> 404, thrown before any controller runs) or a 429 from
 * the throttle middleware never reached this class at all and went
 * completely unlogged. The admin/SPA page loads themselves aren't API
 * traffic and aren't logged here.
 *
 * Logging failures must never break the actual request - wrapped so a
 * full disk or a permissions hiccup degrades to a warning, not a 500 for
 * the customer.
 */
class LogApiRequests
{
    private const REDACTED_FIELDS = ['password', 'password_confirmation', 'card_number', 'card_cvv'];

    /**
     * Any path containing this is a payment attempt (both
     * /events/{id}/purchase and /events/{id}/purchase-guest match) and
     * goes to its own log file instead of the general one - see
     * config/logging.php's "payments" channel.
     */
    private const PAYMENT_PATH_MARKER = '/purchase';

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);

        // Honour an id a caller already generated (lets a client correlate
        // its own trace with ours); otherwise mint one. Either way it goes
        // back on the response so "what request was this" is answerable
        // from just the HTTP exchange, without needing the admin log.
        $requestId = $request->headers->get('X-Request-Id') ?: (string) Str::uuid();

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // Something thrown by a middleware inside this group (most
            // commonly: route model binding failing to find a record)
            // before a controller ever ran. Render it exactly the way
            // Laravel's own exception handler would, so the client gets a
            // byte-for-byte identical response - the only difference is
            // this middleware now gets a chance to log it too.
            $response = $this->renderException($request, $e);
        }

        $response->headers->set('X-Request-Id', $requestId);

        try {
            $this->record($request, $response, $requestId, (microtime(true) - $start) * 1000);
        } catch (Throwable $e) {
            Log::warning('LogApiRequests failed to persist a log entry: '.$e->getMessage());
        }

        return $response;
    }

    private function renderException(Request $request, Throwable $e): Response
    {
        $handler = app(ExceptionHandler::class);
        $handler->report($e);

        return $handler->render($request, $e);
    }

    private function record(Request $request, Response $response, string $requestId, float $durationMs): void
    {
        $status = $response->getStatusCode();
        $path = '/'.ltrim($request->path(), '/');

        $channel = str_contains($path, self::PAYMENT_PATH_MARKER) ? 'payments' : 'api_requests';

        // One JSON object per line (JsonFormatter on both channels, see
        // config/logging.php) - this exact field set is what
        // App\Services\ApiLogReader expects back out when the admin
        // "Logovi" view reads a day's file.
        Log::channel($channel)->info('api_request', [
            'request_id' => $requestId,
            'method' => $request->method(),
            'path' => $path,
            'status_code' => $status,
            'duration_ms' => (int) round($durationMs),
            'ip_address' => $request->ip(),
            'user_id' => $request->user()?->id,
            'request_body' => $this->redact($request->except(['_token'])),
            'response_body' => $this->fullBody($response),
            'error_message' => $status >= 400 ? $this->errorMessage($response) : null,
            'created_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function redact(array $data): array
    {
        foreach (self::REDACTED_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = '[REDACTED]';
            }
        }

        return $data;
    }

    private function fullBody(Response $response): ?string
    {
        $content = method_exists($response, 'getContent') ? (string) $response->getContent() : null;

        return $content === '' ? null : $content;
    }

    private function errorMessage(Response $response): ?string
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? ($decoded['message'] ?? null) : null;
    }
}
