<?php

namespace Modules\Ticketing\Services\Payment;

use Modules\Ticketing\Exceptions\CardDeclinedException;
use Modules\Ticketing\Models\Order;

/**
 * Contract for the (simulated) payment gateway/POS terminal. The purchase
 * flow depends only on this interface, so a real processor can be swapped
 * in later by changing one binding in TicketingServiceProvider.
 */
interface PaymentGatewayInterface
{
    /**
     * @throws CardDeclinedException when the card is declined/expired/the
     *                               cardholder cancels authorization
     */
    public function charge(Order $order, Card $card): PaymentCharge;
}
