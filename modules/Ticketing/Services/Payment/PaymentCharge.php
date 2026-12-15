<?php

namespace Modules\Ticketing\Services\Payment;

/**
 * What a payment gateway hands back after a charge: the raw data it
 * processed, plus a signature over that data so the receiving system can
 * confirm it wasn't tampered with in transit. This is the same shape real
 * gateways use for webhooks/POS receipts (e.g. Stripe's signed event
 * payloads) - simulated here, but structurally identical.
 */
final class PaymentCharge
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload,
        public readonly string $signature,
    ) {}
}
