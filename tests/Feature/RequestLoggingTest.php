<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\RequestLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ticketing\Models\Event;
use Tests\Concerns\CreatesAdminUsers;
use Tests\TestCase;

/**
 * App\Http\Middleware\LogApiRequests - core infrastructure, applied to
 * every /api/* request (bootstrap/app.php), read by the Ticketing admin
 * panel's "Logovi" tab but owned by the core so any future module's API
 * traffic gets captured the same way without that module doing anything.
 */
class RequestLoggingTest extends TestCase
{
    use CreatesAdminUsers, RefreshDatabase;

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

        $response = $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/logs?errors_only=1');

        $response->assertOk()->assertSee('/api/login', false)->assertDontSee('/api/events', false);
    }

    public function test_every_request_gets_a_unique_id_echoed_back_on_the_response(): void
    {
        $response = $this->getJson('/api/events');
        $headerId = $response->headers->get('X-Request-Id');

        $this->assertNotEmpty($headerId);

        $log = RequestLog::where('path', '/api/events')->latest('id')->first();
        $this->assertSame($headerId, $log->request_id);
    }

    public function test_a_caller_supplied_request_id_is_honoured_instead_of_generating_a_new_one(): void
    {
        $response = $this->getJson('/api/events', ['X-Request-Id' => 'caller-supplied-id-123']);

        $this->assertSame('caller-supplied-id-123', $response->headers->get('X-Request-Id'));
        $this->assertDatabaseHas('request_logs', [
            'path' => '/api/events',
            'request_id' => 'caller-supplied-id-123',
        ]);
    }

    public function test_the_admin_logs_page_can_be_searched_by_request_id(): void
    {
        $response = $this->getJson('/api/events');
        $requestId = $response->headers->get('X-Request-Id');

        $found = $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/logs?q='.$requestId);
        $found->assertOk()->assertSee($requestId, false);

        $notFound = $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/logs?q=no-such-id-exists');
        $notFound->assertOk()->assertDontSee($requestId, false);
    }

    public function test_the_admin_logs_page_can_be_searched_by_request_body_content(): void
    {
        $this->postJson('/api/login', ['email' => 'findme@example.com', 'password' => 'wrong']);

        $response = $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/logs?q=findme@example.com');

        $response->assertOk()->assertSee('findme@example.com', false);
    }

    public function test_a_404_from_a_failed_route_model_binding_is_still_logged(): void
    {
        // This throws ModelNotFoundException inside Laravel's own
        // SubstituteBindings middleware, before any controller runs -
        // LogApiRequests has to be prepended (not appended) to the "api"
        // group to ever see this at all. Regression test for that ordering.
        $response = $this->getJson('/api/tickets/no-such-code/barcode');

        $response->assertNotFound();

        $log = RequestLog::where('path', '/api/tickets/no-such-code/barcode')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertSame(404, $log->status_code);
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
        $this->assertSame($response->headers->get('X-Request-Id'), $log->request_id);
    }

    public function test_the_response_body_is_stored_in_full_not_truncated(): void
    {
        // The event list response for a few seeded events comfortably
        // exceeds what the old 2000-character truncation allowed through -
        // the admin "Logovi" view needs the whole thing, not a clipped
        // excerpt.
        Event::factory()->count(30)->create();

        $this->getJson('/api/events');

        $log = RequestLog::where('path', '/api/events')->latest('id')->first();

        $this->assertGreaterThan(2000, strlen($log->response_body));
        $this->assertStringNotContainsString('skraćeno', $log->response_body);
    }
}
