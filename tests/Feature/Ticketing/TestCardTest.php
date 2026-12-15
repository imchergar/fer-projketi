<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Tests\TestCase;

/**
 * The checkout form's test cards (shown directly on the page, same idea as
 * Stripe's/WSPay's published test numbers) drive specific, reproducible
 * outcomes - see Modules\Ticketing\Services\Payment\SimulatedPaymentGateway.
 * A declined card must leave no trace: no order, no reserved ticket.
 */
class TestCardTest extends TestCase
{
    use RefreshDatabase;

    private function purchase(string $cardNumber, string $expiry = '12/30'): TestResponse
    {
        Queue::fake();
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10]);

        return $this->actingAs($user, 'sanctum')->postJson(
            "/api/events/{$event->id}/purchase",
            [
                'quantity' => 1,
                'card_name' => 'Test Kupac',
                'card_number' => $cardNumber,
                'card_expiry' => $expiry,
                'card_cvv' => '123',
            ],
        );
    }

    public function test_the_approved_test_card_succeeds(): void
    {
        $this->purchase('4242424242424242')
            ->assertCreated()
            ->assertJsonPath('data.payment.verified', true);
    }

    public function test_the_declined_test_card_is_rejected_with_a_clear_reason(): void
    {
        $this->purchase('4000000000000002')
            ->assertStatus(402)
            ->assertJsonPath('message', 'Kartica je odbijena od strane banke.');
    }

    public function test_the_expired_test_card_is_rejected(): void
    {
        $this->purchase('4000000000000069')
            ->assertStatus(402)
            ->assertJsonPath('message', 'Kartica je istekla.');
    }

    public function test_a_card_with_a_past_expiry_date_is_rejected_even_if_not_a_named_test_card(): void
    {
        $this->purchase('4242424242424242', '01/20')
            ->assertStatus(402)
            ->assertJsonPath('message', 'Kartica je istekla.');
    }

    public function test_the_cancelled_test_card_is_rejected(): void
    {
        $this->purchase('4000000000009995')
            ->assertStatus(402)
            ->assertJsonPath('message', 'Kupac je otkazao autorizaciju plaćanja.');
    }

    public function test_a_declined_card_reserves_no_ticket_and_creates_no_order(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $event = Event::factory()->create(['capacity' => 10, 'tickets_sold' => 0]);

        $this->actingAs($user, 'sanctum')->postJson(
            "/api/events/{$event->id}/purchase",
            [
                'quantity' => 1,
                'card_name' => 'Test Kupac',
                'card_number' => '4000000000000002',
                'card_expiry' => '12/30',
                'card_cvv' => '123',
            ],
        )->assertStatus(402);

        $this->assertSame(0, $event->fresh()->tickets_sold);
        $this->assertSame(0, Order::count());
    }

    public function test_an_invalid_card_number_fails_the_luhn_check(): void
    {
        $this->purchase('1234567812345678')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['card_number']);
    }
}
