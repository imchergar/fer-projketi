<?php

namespace Modules\Ticketing\Services\Payment;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Resolves config('ticketing.payment.gateway') into a concrete
 * PaymentGatewayInterface instance. Nothing that uses a gateway
 * (TicketPurchaseService, OrderController, ...) ever names a concrete
 * class - they depend on PaymentGatewayInterface, and this factory is the
 * only place that turns a config string into an actual object.
 *
 * A driver is given one of two ways:
 *  - a short name registered in DRIVERS below (today: "simulated"), or
 *  - the fully-qualified class name of any class implementing
 *    PaymentGatewayInterface, so a brand new gateway can be dropped in
 *    and selected via config/env without ever touching this file.
 *
 * Either way the class is built through the container (see
 * TicketingServiceProvider::register() for the contextual binding that
 * feeds SimulatedPaymentGateway its secret), so a real gateway's
 * constructor can depend on its own config, an HTTP client, or anything
 * else the container already knows how to resolve.
 */
class PaymentGatewayFactory
{
    /** @var array<string, class-string<PaymentGatewayInterface>> */
    private const DRIVERS = [
        'simulated' => SimulatedPaymentGateway::class,
    ];

    public function __construct(
        private readonly Container $container,
    ) {}

    public function make(string $driver): PaymentGatewayInterface
    {
        $class = self::DRIVERS[$driver] ?? $driver;

        if (! is_a($class, PaymentGatewayInterface::class, true)) {
            throw new InvalidArgumentException(
                "Payment gateway driver [{$driver}] is neither a registered driver name nor a class implementing ".PaymentGatewayInterface::class.'.'
            );
        }

        return $this->container->make($class);
    }
}
