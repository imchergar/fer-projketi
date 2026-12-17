<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\TestCase;

/**
 * This app's api routes are JSON-only, but Laravel decides whether a
 * request "expects JSON" by inspecting the Accept header (application/json,
 * or an X-Requested-With: XMLHttpRequest header) - not by which route
 * matched. A client that sends a generic wildcard Accept header (curl
 * without an explicit header, or Swagger UI's own "Try it out" button)
 * used to get Laravel's full styled HTML error page for a 404/405 on an
 * api route - reproduced live with the exact request Swagger sends. See
 * bootstrap/app.php.
 */
class ApiErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_404_on_an_api_route_is_json_even_without_an_explicit_accept_header(): void
    {
        $response = $this->call('GET', '/api/this-route-does-not-exist', server: [
            'HTTP_ACCEPT' => '*/*',
        ]);

        $response->assertStatus(404);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertJson(['message' => 'Traženi resurs nije pronađen.']);
    }

    public function test_a_404_from_a_missing_model_on_an_api_route_is_json_without_an_explicit_accept_header(): void
    {
        // The exact shape of bug this was found from: a ticket code (or
        // event id, order id, ...) that doesn't exist, requested the way
        // Swagger UI's "Try it out" actually sends it.
        $response = $this->call('GET', '/api/events/999999', server: [
            'HTTP_ACCEPT' => '*/*',
        ]);

        $response->assertStatus(404);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertJson(['message' => 'Traženi resurs nije pronađen.']);
    }

    public function test_a_405_on_an_api_route_is_json_without_an_explicit_accept_header(): void
    {
        Event::factory()->create();

        $response = $this->call('DELETE', '/api/events', server: [
            'HTTP_ACCEPT' => '*/*',
        ]);

        $response->assertStatus(405);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertJson(['message' => 'Ova metoda nije dopuštena za ovu rutu.']);
    }

    public function test_a_404_on_a_non_api_route_still_gets_the_normal_html_error_page(): void
    {
        // The fix is scoped to /api/* - a bare-browser 404 on anything else
        // (there isn't much else in this app, but the principle matters)
        // should still behave like a normal Laravel app, not force JSON on
        // a human looking at a web page.
        $response = $this->get('/this-page-does-not-exist');

        $response->assertStatus(404);
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    public function test_a_plain_abort_on_an_api_route_does_not_leak_a_stack_trace(): void
    {
        // OrderController::show()'s abort_unless(..., 403, '...') is a
        // generic Symfony HttpException with no renderer of its own -
        // only the 404/405/429 cases above had one. Without the catch-all
        // in bootstrap/app.php, this falls through to Laravel's default
        // handler, which - with APP_DEBUG=true - puts the full exception
        // class, file, line, and stack trace straight into the response.
        Queue::fake();

        $owner = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);
        $order = app(TicketPurchaseService::class)
            ->purchase($owner, $event, 1);

        $otherUser = User::factory()->create();

        $response = $this->actingAs($otherUser, 'sanctum')
            ->getJson("/api/orders/{$order->id}");

        $response->assertStatus(403);
        $response->assertExactJson(['message' => 'Nemate pravo pregleda ove narudžbe.']);
        $response->assertJsonMissingPath('exception');
        $response->assertJsonMissingPath('trace');
        $response->assertJsonMissingPath('file');
    }

    public function test_a_validation_error_is_json_without_an_explicit_accept_header(): void
    {
        $response = $this->call('POST', '/api/login', server: ['HTTP_ACCEPT' => '*/*']);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['email', 'password']);
    }
}
