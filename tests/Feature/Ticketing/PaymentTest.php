<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Services\Payment\PaymentVerifier;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchasing_stores_a_verified_signed_payment_record(): void
    {
        Queue::fake();

        $event = Event::factory()->create(['price' => 25, 'capacity' => 10]);
        $user = User::factory()->create();

        $order = app(TicketPurchaseService::class)->purchase($user, $event, 2);
        $payment = $order->payment;

        $this->assertNotNull($payment);
        $this->assertTrue($payment->verified);
        $this->assertSame('50.00', number_format((float) $payment->amount, 2, '.', ''));
        $this->assertNotEmpty($payment->transaction_id);
        $this->assertNotEmpty($payment->signature);
        $this->assertSame($order->id, $payment->payload['order_id']);
    }

    public function test_the_stored_signature_is_independently_verifiable(): void
    {
        Queue::fake();

        $event = Event::factory()->create();
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 1);

        $verifier = app(PaymentVerifier::class);

        $this->assertTrue($verifier->verify($order->payment->payload, $order->payment->signature));
    }

    public function test_a_tampered_payload_fails_signature_verification(): void
    {
        Queue::fake();

        $event = Event::factory()->create();
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 1);

        $tamperedPayload = $order->payment->payload;
        $tamperedPayload['amount'] = '0.01'; // attacker lowering the charged amount

        $verifier = app(PaymentVerifier::class);

        $this->assertFalse($verifier->verify($tamperedPayload, $order->payment->signature));
    }

    public function test_payment_details_are_visible_on_the_order_endpoint(): void
    {
        Queue::fake();

        $event = Event::factory()->create();
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 1);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.payment.verified', true)
            ->assertJsonPath('data.payment.transaction_id', $order->payment->transaction_id)
            ->assertJsonStructure(['data' => ['payment' => ['card_last4', 'method', 'signature']]]);
    }
}
