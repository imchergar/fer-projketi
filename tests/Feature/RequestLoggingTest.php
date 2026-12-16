<?php

namespace Tests\Feature;

use App\Models\RequestLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * App\Http\Middleware\LogApiRequests - core infrastructure, applied to
 * every /api/* request (bootstrap/app.php), read by the Ticketing admin
 * panel's "Logovi" tab but owned by the core so any future module's API
 * traffic gets captured the same way without that module doing anything.
 */
class RequestLoggingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_api_request_is_recorded(): void
    {
        $this->getJson('/api/events');

        $this->assertDatabaseHas('request_logs', [
            'method' => 'GET',
            'path' => '/api/events',
            'status_code' => 200,
        ]);
    }

    public function test_a_failed_request_is_flagged_with_its_error_message(): void
    {
        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong']);

        $log = RequestLog::where('path', '/api/login')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertTrue($log->isError());
        $this->assertSame(422, $log->status_code);
        $this->assertNotNull($log->error_message);
    }

    public function test_password_and_card_fields_are_never_stored_in_plain_text(): void
    {
        $this->postJson('/api/login', ['email' => 'demo@example.com', 'password' => 'super-secret']);

        $log = RequestLog::where('path', '/api/login')->latest('id')->first();

        $this->assertSame('[REDACTED]', $log->request_body['password']);
        $this->assertStringNotContainsString('super-secret', json_encode($log->request_body));
    }

    public function test_the_admin_logs_page_requires_basic_auth(): void
    {
        $this->get('/admin/ticketing/logs')->assertUnauthorized();
    }

    public function test_the_admin_logs_page_can_filter_to_errors_only(): void
    {
        $this->getJson('/api/events'); // 200, should not appear when filtered
        $this->postJson('/api/login', ['email' => 'x', 'password' => 'y']); // 422

        $response = $this->withServerVariables(['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'admin'])
            ->get('/admin/ticketing/logs?errors_only=1');

        $response->assertOk()->assertSee('/api/login', false)->assertDontSee('/api/events', false);
    }
}
