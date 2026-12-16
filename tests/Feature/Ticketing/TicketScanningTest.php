<?php

namespace Tests\Feature\Ticketing;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Mail\TicketsPurchased;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\Concerns\CreatesAdminUsers;
use Tests\TestCase;

class TicketScanningTest extends TestCase
{
    use CreatesAdminUsers, RefreshDatabase;

    private function buyTicket(): Order
    {
        Queue::fake();
        Mail::fake();
        $user = User::factory()->create();
        $event = Event::factory()->create(['name' => 'Stand-up Comedy Night: Zagreb']);

        return app(TicketPurchaseService::class)->purchase($user, $event, 1);
    }

    public function test_ticket_code_is_built_from_the_event_and_its_year_plus_a_random_code(): void
    {
        $order = $this->buyTicket();
        $ticket = $order->tickets->first();

        // 8-character random suffix - not the ticket's row id or any other
        // sequential value, so seeing one valid code never implies what
        // the next one looks like.
        $this->assertMatchesRegularExpression('/^[A-Z0-9]+-\d{4}-[A-Z0-9]{8}$/', $ticket->code);
        $this->assertStringContainsString((string) $order->event->starts_at->format('Y'), $ticket->code);
        $this->assertStringNotContainsString(sprintf('%06d', $ticket->id), $ticket->code);
    }

    public function test_two_tickets_in_the_same_order_get_different_random_codes(): void
    {
        Queue::fake();
        Mail::fake();
        $event = Event::factory()->create(['capacity' => 10]);

        $order = app(TicketPurchaseService::class)->purchase(User::factory()->create(), $event, 2);

        [$first, $second] = $order->tickets;

        $this->assertNotSame($first->code, $second->code);
    }

    public function test_a_purchase_queues_a_tickets_email_to_the_buyer(): void
    {
        Queue::fake();
        Mail::fake();
        $user = User::factory()->create();
        $event = Event::factory()->create();

        $order = app(TicketPurchaseService::class)->purchase($user, $event, 2);

        Mail::assertQueued(TicketsPurchased::class, fn ($mail) => $mail->order->id === $order->id
            && $mail->hasTo($user->email));
    }

    public function test_the_barcode_endpoint_returns_an_svg_image_without_authentication(): void
    {
        $order = $this->buyTicket();
        $ticket = $order->tickets->first();

        $response = $this->get("/api/tickets/{$ticket->code}/barcode");

        $response->assertOk();
        $this->assertStringContainsString('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $response->getContent());
    }

    public function test_scanning_a_ticket_requires_admin_basic_auth(): void
    {
        $order = $this->buyTicket();
        $ticket = $order->tickets->first();

        $this->postJson("/api/tickets/{$ticket->code}/scan")->assertUnauthorized();
    }

    public function test_a_ticket_can_be_scanned_exactly_once(): void
    {
        $order = $this->buyTicket();
        $ticket = $order->tickets->first();

        $this->withServerVariables($this->basicAuthAs(UserRole::Operator))
            ->postJson("/api/tickets/{$ticket->code}/scan")
            ->assertOk()
            ->assertJsonPath('status', 'scanned');

        $this->assertNotNull($ticket->fresh()->scanned_at);

        // Second scan of the same ticket must not silently succeed again -
        // this is the actual anti-fraud guarantee ("single use" only means
        // something if a second attempt is rejected).
        $this->withServerVariables($this->basicAuthAs(UserRole::Operator))
            ->postJson("/api/tickets/{$ticket->code}/scan")
            ->assertStatus(409)
            ->assertJsonPath('status', 'already_scanned');
    }

    public function test_scanning_an_unknown_code_404s(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::Operator))
            ->postJson('/api/tickets/DOES-NOT-EXIST/scan')
            ->assertNotFound();
    }

    public function test_a_support_user_can_authenticate_but_cannot_scan(): void
    {
        // Support can look at the admin dashboard/logs but checking people
        // in at the door is an Operator-level action - see
        // modules/Ticketing/routes/api.php.
        $order = $this->buyTicket();
        $ticket = $order->tickets->first();

        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->postJson("/api/tickets/{$ticket->code}/scan")
            ->assertForbidden();

        $this->assertNull($ticket->fresh()->scanned_at);
    }
}
