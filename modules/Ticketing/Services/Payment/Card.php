<?php

namespace Modules\Ticketing\Services\Payment;

/**
 * What the checkout form collects - never persisted as-is (only the last 4
 * digits + brand end up in the Payment record, see TicketPurchaseService).
 */
final class Card
{
    public function __construct(
        public readonly string $holderName,
        public readonly string $number,
        public readonly string $expiry, // MM/YY
        public readonly string $cvv,
    ) {}

    public function digitsOnly(): string
    {
        return preg_replace('/\s+/', '', $this->number);
    }

    public function last4(): string
    {
        return substr($this->digitsOnly(), -4);
    }

    public function brand(): string
    {
        return match (true) {
            str_starts_with($this->digitsOnly(), '4') => 'visa',
            str_starts_with($this->digitsOnly(), '5') => 'mastercard',
            str_starts_with($this->digitsOnly(), '3') => 'amex',
            default => 'card',
        };
    }

    /**
     * A default, always-approved card for internal callers (tests, admin
     * actions) that don't go through the checkout form and so have no real
     * card input to simulate against.
     */
    public static function fakeApproved(): self
    {
        return new self('Test Card', '4242424242424242', '12/30', '123');
    }
}
