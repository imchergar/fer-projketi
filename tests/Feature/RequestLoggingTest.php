<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Modules\Ticketing\Models\Event;
use Tests\Concerns\CreatesAdminUsers;
use Tests\TestCase;

/**
 * App\Http\Middleware\LogApiRequests - core infrastructure, applied to
 * every /api/* request (bootstrap/app.php). Writes to plain daily log
 * files (config/logging.php: "api_requests" and "payments" channels), not
 * a database table - see App\Services\ApiLogReader, which the Ticketing
 * admin panel's "Logovi" tab uses to read them back.
 *
 * Each test clears today's two log files first (a previous test in the
 * same run may have already written to them) so assertions here are about
 * what *this* test produced, and deletes them afterwards so repeated test
 * runs don't pile up log files under storage/logs.
 */
class RequestLoggingTest extends TestCase
{
    use CreatesAdminUsers, RefreshDatabase;

    private string $generalLogPath;

    private string $paymentsLogPath;

    protected function setUp(): void
    {
        parent::setUp();

        $today = now()->format('Y-m-d');
        $this->generalLogPath = storage_path("logs/api-requests-{$today}.log");
        $this->paymentsLogPath = storage_path("logs/payments-{$today}.log");

        File::delete([$this->generalLogPath, $this->paymentsLogPath]);
    }

    protected function tearDown(): void
    {
        File::delete([$this->generalLogPath, $this->paymentsLogPath]);

        parent::tearDown();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readGeneralLog(): array
    {
        return $this->readLogFile($this->generalLogPath);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readPaymentsLog(): array
    {
        return $this->readLogFile($this->paymentsLogPath);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readLogFile(string $path): array
    {
        if (! File::exists($path)) {
            return [];
        }

        $entries = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $entries[] = json_decode($line, true)['context'];
        }

        return $entries;
    }

    public function test_an_api_request_is_recorded_in_the_general_log_file(): void
    {
        $this->getJson('/api/events');

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/events');

        $this->assertNotNull($entry);
        $this->assertSame('GET', $entry['method']);
        $this->assertSame(200, $entry['status_code']);
    }

    public function test_a_failed_request_is_flagged_with_its_error_message(): void
    {
        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong']);

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/login');

        $this->assertNotNull($entry);
        $this->assertSame(422, $entry['status_code']);
        $this->assertNotNull($entry['error_message']);
    }

    public function test_password_and_card_fields_are_never_stored_in_plain_text(): void
    {
        $this->postJson('/api/login', ['email' => 'demo@example.com', 'password' => 'super-secret']);

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/login');

        $this->assertSame('[REDACTED]', $entry['request_body']['password']);
        $this->assertStringNotContainsString('super-secret', json_encode($entry['request_body']));
    }

    public function test_a_purchase_attempt_is_recorded_in_the_payments_log_not_the_general_log(): void
    {
        $this->postJson('/api/events/999999/purchase-guest', []);

        $this->assertNotEmpty($this->readPaymentsLog());
        $this->assertEmpty(collect($this->readGeneralLog())->firstWhere('path', '/api/events/999999/purchase-guest'));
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

    public function test_the_admin_logs_page_can_switch_to_the_payments_channel(): void
    {
        $this->postJson('/api/events/999999/purchase-guest', []);
        $this->getJson('/api/events');

        $response = $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/logs?channel=payments');

        $response->assertOk()
            ->assertSee('/api/events/999999/purchase-guest', false)
            ->assertDontSee('>/api/events<', false);
    }

    public function test_the_admin_logs_page_shows_a_notice_for_a_date_with_no_log_file(): void
    {
        $response = $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/logs?date=2000-01-01');

        $response->assertOk()->assertSee('ne postoji datoteka', false);
    }

    public function test_every_request_gets_a_unique_id_echoed_back_on_the_response(): void
    {
        $response = $this->getJson('/api/events');
        $headerId = $response->headers->get('X-Request-Id');

        $this->assertNotEmpty($headerId);

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/events');
        $this->assertSame($headerId, $entry['request_id']);
    }

    public function test_a_caller_supplied_request_id_is_honoured_instead_of_generating_a_new_one(): void
    {
        $response = $this->getJson('/api/events', ['X-Request-Id' => 'caller-supplied-id-123']);

        $this->assertSame('caller-supplied-id-123', $response->headers->get('X-Request-Id'));

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/events');
        $this->assertSame('caller-supplied-id-123', $entry['request_id']);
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

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/tickets/no-such-code/barcode');

        $this->assertNotNull($entry);
        $this->assertSame(404, $entry['status_code']);
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
        $this->assertSame($response->headers->get('X-Request-Id'), $entry['request_id']);
    }

    public function test_the_response_body_is_stored_in_full_not_truncated(): void
    {
        // The event list response for a few seeded events comfortably
        // exceeds what the old 2000-character truncation allowed through -
        // the admin "Logovi" view needs the whole thing, not a clipped
        // excerpt.
        Event::factory()->count(30)->create();

        $this->getJson('/api/events');

        $entry = collect($this->readGeneralLog())->firstWhere('path', '/api/events');

        $this->assertGreaterThan(2000, strlen($entry['response_body']));
        $this->assertStringNotContainsString('skraćeno', $entry['response_body']);
    }
}
