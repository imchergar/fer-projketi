<?php

namespace Modules\Ticketing\Services\Payment;

use Illuminate\Support\Str;
use Modules\Ticketing\Models\Order;

/**
 * Stands in for a real payment processor / POS terminal. The task only
 * asks for payment to be simulated (no real money moves), but a believable
 * simulation still produces the same artifact a real one would: a
 * transaction id, a masked card, and a signed payload - not just a
 * boolean "it worked".
 */
class SimulatedPaymentGateway implements PaymentGatewayInterface
{
    private const BRANDS = ['visa', 'mastercard', 'amex'];

    public function __construct(
        private readonly string $secret,
    ) {}

    public function charge(Order $order): PaymentCharge
    {
        $payload = [
            'transaction_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'amount' => number_format((float) $order->total_price, 2, '.', ''),
            'currency' => 'EUR',
            'card_brand' => fake()->randomElement(self::BRANDS),
            'card_last4' => (string) random_int(1000, 9999),
            'captured_at' => now()->toIso8601String(),
        ];

        return new PaymentCharge($payload, $this->sign($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES), $this->secret);
    }
}
