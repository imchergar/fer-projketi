<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\TestCase;

class GuestCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function individualPayload(array $overrides = []): array
    {
        return array_merge([
            'quantity' => 1,
            'buyer_type' => 'individual',
            'first_name' => 'Ana',
            'last_name' => 'Anić',
            'email' => 'ana@example.com',
            'phone' => '0911234567',
            'address' => 'Ilica 1, Zagreb',
            'card_name' => 'Ana Anić',
            'card_number' => '4242424242424242',
            'card_expiry' => '12/30',
            'card_cvv' => '123',
        ], $overrides);
    }

    public function test_a_guest_can_buy_a_ticket_without_an_account(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10]);

        $response = $this->postJson(
            "/api/events/{$event->id}/purchase-guest",
            $this->individualPayload(),
        );

        $response->assertCreated()
            ->assertJsonPath('data.buyer.first_name', 'Ana')
            ->assertJsonStructure(['data' => ['guest_token']]);

        $this->assertDatabaseHas('users', ['email' => 'ana@example.com']);
    }

    public function test_the_guest_purchase_creates_no_password_the_guest_could_log_in_with(): void
    {
        Queue::fake();
        $event = Event::factory()->create();

        $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload());

        $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertUnprocessable();
    }

    public function test_repeat_guest_purchases_with_the_same_email_reuse_the_same_crm_user(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10]);

        $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload());
        $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload());

        $this->assertSame(1, User::where('email', 'ana@example.com')->count());
    }

    public function test_a_business_purchase_requires_company_name_and_a_valid_oib(): void
    {
        Queue::fake();
        $event = Event::factory()->create();

        $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload([
            'buyer_type' => 'business',
            // missing company_name and oib
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['company_name', 'oib']);

        $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload([
            'buyer_type' => 'business',
            'company_name' => 'Fer Projekti d.o.o.',
            'oib' => '12345678900', // wrong check digit
        ]))->assertUnprocessable()->assertJsonValidationErrors(['oib']);
    }

    public function test_a_business_purchase_succeeds_with_a_valid_oib(): void
    {
        Queue::fake();
        $event = Event::factory()->create();

        $response = $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload([
            'buyer_type' => 'business',
            'company_name' => 'Fer Projekti d.o.o.',
            'oib' => '12345678903', // valid MOD 11-10 check digit
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.buyer.company_name', 'Fer Projekti d.o.o.')
            ->assertJsonPath('data.buyer.oib', '12345678903');
    }

    public function test_a_guest_can_view_their_own_order_via_the_guest_token(): void
    {
        Queue::fake();
        $event = Event::factory()->create();

        $order = $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload())
            ->json('data');

        $this->getJson("/api/orders/{$order['id']}?guest_token={$order['guest_token']}")
            ->assertOk()
            ->assertJsonPath('data.id', $order['id']);
    }

    public function test_a_guest_order_cannot_be_viewed_with_the_wrong_token(): void
    {
        Queue::fake();
        $event = Event::factory()->create();

        $order = $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload())
            ->json('data');

        $this->getJson("/api/orders/{$order['id']}?guest_token=wrong-token")
            ->assertForbidden();

        $this->getJson("/api/orders/{$order['id']}")
            ->assertForbidden();
    }

    public function test_logged_in_orders_still_require_the_owner_and_are_unaffected_by_guest_tokens(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $event = Event::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 1);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/orders/{$order->id}")
            ->assertOk();

        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')
            ->getJson("/api/orders/{$order->id}")
            ->assertForbidden();
    }

    public function test_a_guest_can_buy_with_the_email_of_a_deleted_user_without_reviving_the_account(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10]);
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $user->delete();

        $this->postJson("/api/events/{$event->id}/purchase-guest", $this->individualPayload())
            ->assertCreated();

        $this->assertSame(1, $user->ticketingOrders()->count());
        $this->assertSoftDeleted($user);
    }
}
