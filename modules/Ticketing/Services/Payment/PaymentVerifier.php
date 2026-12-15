<?php

namespace Modules\Ticketing\Services\Payment;

/**
 * Independently re-checks a gateway's signature - the exact step a real
 * integration performs on every webhook/POS response before trusting it
 * (this is how Stripe/PayPal-style signature verification works: recompute
 * the HMAC over the payload with the shared secret and compare in constant
 * time, never just "trust what was sent").
 */
class PaymentVerifier
{
    public function __construct(
        private readonly string $secret,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verify(array $payload, string $signature): bool
    {
        $expected = hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES), $this->secret);

        return hash_equals($expected, $signature);
    }
}
