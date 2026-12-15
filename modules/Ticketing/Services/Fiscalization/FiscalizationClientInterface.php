<?php

namespace Modules\Ticketing\Services\Fiscalization;

use Modules\Ticketing\Models\Order;

/**
 * Contract for the external fiscalization service. The job and the purchase
 * flow depend only on this interface, so the random mock can be swapped for
 * a real HTTP client later by changing a single binding in
 * TicketingServiceProvider.
 */
interface FiscalizationClientInterface
{
    /**
     * Report a paid order to the fiscalization service.
     *
     * Implementations MUST be idempotent with respect to $order->id: calling
     * report() again for an order that was already reported successfully
     * must return the same result instead of registering a second,
     * duplicate fiscal record.
     *
     * @throws FiscalizationException on a failed/unreachable response
     */
    public function report(Order $order): FiscalizationResult;
}
