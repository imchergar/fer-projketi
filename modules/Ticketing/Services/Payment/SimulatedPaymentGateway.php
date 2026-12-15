<?php

namespace Modules\Ticketing\Services\Payment;

use Carbon\Carbon;
use Illuminate\Support\Str;
use Modules\Ticketing\Exceptions\CardDeclinedException;
use Modules\Ticketing\Models\Order;

/**
 * Stands in for a real payment processor / POS terminal (WSPay, CorvusPay,
 * Stripe...). The task only asks for payment to be simulated (no real money
 * moves), but a believable simulation still produces the same artifact a
 * real one would: a transaction id, a masked card, and a signed payload -
 * not just a boolean "it worked". It also behaves like every real test
 * mode does: a handful of published card numbers drive specific outcomes
 * (declined, expired, cardholder-cancelled), everything else is approved.
 */
class SimulatedPaymentGateway implements PaymentGatewayInterface
{
    /**
     * Test card numbers shown directly on the checkout form - same idea as
     * Stripe's/WSPay's documented test cards, so anyone testing the
     * checkout can reliably trigger each outcome instead of hoping for a
     * particular random result.
     */
    public const TEST_CARDS = [
        '4242424242424242' => null, // approved
        '4000000000000002' => 'Kartica je odbijena od strane banke.',
        '4000000000000069' => 'Kartica je istekla.',
        '4000000000009995' => 'Kupac je otkazao autorizaciju plaćanja.',
    ];

    public function __construct(
        private readonly string $secret,
    ) {}

    public function charge(Order $order, Card $card): PaymentCharge
    {
        $this->evaluate($card);

        $payload = [
            'transaction_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'amount' => number_format((float) $order->total_price, 2, '.', ''),
            'currency' => 'EUR',
            'card_brand' => $card->brand(),
            'card_last4' => $card->last4(),
            'captured_at' => now()->toIso8601String(),
        ];

        return new PaymentCharge($payload, $this->sign($payload));
    }

    /**
     * @throws CardDeclinedException
     */
    private function evaluate(Card $card): void
    {
        $reason = self::TEST_CARDS[$card->digitsOnly()] ?? null;

        if ($reason !== null) {
            throw new CardDeclinedException($reason);
        }

        // Any card not in the table above is approved unless it's actually
        // expired by the date typed into the form - real validation, not
        // just a lookup table, for every number outside the test set.
        [$month, $year] = array_pad(explode('/', $card->expiry), 2, null);

        if ($month && $year && Carbon::createFromDate(2000 + (int) $year, (int) $month, 1)->endOfMonth()->isPast()) {
            throw new CardDeclinedException('Kartica je istekla.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES), $this->secret);
    }
}
