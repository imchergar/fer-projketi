<?php

namespace App\Http\Middleware;

use App\Models\RequestLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records every API request/response for the admin "Logovi" view (see
 * Ticketing's AdminController::logs(), which reads this core-owned table).
 * Applied to the "api" middleware group only (bootstrap/app.php) - the
 * admin/SPA page loads themselves aren't API traffic and aren't logged
 * here.
 *
 * Logging failures must never break the actual request - wrapped so a
 * full `request_logs` table or DB hiccup degrades to a log line, not a 500
 * for the customer.
 */
class LogApiRequests
{
    private const REDACTED_FIELDS = ['password', 'password_confirmation', 'card_number', 'card_cvv'];

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);

        // Honour an id a caller already generated (lets a client correlate
        // its own trace with ours); otherwise mint one. Either way it goes
        // back on the response so "what request was this" is answerable
        // from just the HTTP exchange, without needing the admin log.
        $requestId = $request->headers->get('X-Request-Id') ?: (string) Str::uuid();

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        try {
            $this->record($request, $response, $requestId, (microtime(true) - $start) * 1000);
        } catch (Throwable $e) {
            Log::warning('LogApiRequests failed to persist a log entry: '.$e->getMessage());
        }

        return $response;
    }

    private function record(Request $request, Response $response, string $requestId, float $durationMs): void
    {
        $status = $response->getStatusCode();

        RequestLog::create([
            'request_id' => $requestId,
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
            'status_code' => $status,
            'duration_ms' => (int) round($durationMs),
            'ip_address' => $request->ip(),
            'user_id' => $request->user()?->id,
            'request_body' => $this->redact($request->except(['_token'])),
            'response_body' => $this->fullBody($response),
            'error_message' => $status >= 400 ? $this->errorMessage($response) : null,
            'created_at' => now(),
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
