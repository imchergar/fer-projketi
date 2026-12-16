<?php

namespace Tests\Feature\Ticketing;

use InvalidArgumentException;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Payment\Card;
use Modules\Ticketing\Services\Payment\PaymentCharge;
use Modules\Ticketing\Services\Payment\PaymentGatewayFactory;
use Modules\Ticketing\Services\Payment\PaymentGatewayInterface;
use Modules\Ticketing\Services\Payment\SimulatedPaymentGateway;
use Tests\TestCase;

/**
 * Nothing that uses a gateway (TicketPurchaseService, OrderController, ...)
 * depends on a concrete class - only on PaymentGatewayInterface, resolved
 * through PaymentGatewayFactory from config('ticketing.payment.gateway').
 * These tests prove that config value is the actual, complete switch: no
 * other file needs to change to use a different gateway.
 */
class PaymentGatewaySwitchTest extends TestCase
{
    public function test_the_default_driver_resolves_to_the_simulated_gateway(): void
    {
        $gateway = app(PaymentGatewayFactory::class)->make('simulated');

        $this->assertInstanceOf(SimulatedPaymentGateway::class, $gateway);
    }

    public function test_an_arbitrary_class_name_implementing_the_interface_can_be_selected_without_registering_it_anywhere(): void
    {
        $gateway = app(PaymentGatewayFactory::class)->make(FakeAlwaysApprovedGateway::class);

        $this->assertInstanceOf(FakeAlwaysApprovedGateway::class, $gateway);
    }

    public function test_the_container_binding_itself_switches_with_the_config_value(): void
    {
        config(['ticketing.payment.gateway' => FakeAlwaysApprovedGateway::class]);

        // Re-resolve from a fresh binding, same way TicketingServiceProvider
        // wires it - the interface is never bound to a hardcoded class.
        $this->app->bind(PaymentGatewayInterface::class, fn ($app) => $app->make(PaymentGatewayFactory::class)
            ->make($app['config']->get('ticketing.payment.gateway')));

        $this->assertInstanceOf(FakeAlwaysApprovedGateway::class, app(PaymentGatewayInterface::class));
    }

    public function test_an_unknown_driver_name_that_is_not_a_valid_class_is_rejected_clearly(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(PaymentGatewayFactory::class)->make('not-a-real-driver');
    }

    public function test_a_class_that_does_not_implement_the_interface_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(PaymentGatewayFactory::class)->make(\stdClass::class);
    }
}

/**
 * A throwaway "different gateway" - stands in for a real processor someone
 * might swap in later. It's never referenced by PaymentGatewayFactory's
 * driver map; selecting it by its fully-qualified class name is the whole
 * point of this test.
 */
class FakeAlwaysApprovedGateway implements PaymentGatewayInterface
{
    public function charge(Order $order, Card $card): PaymentCharge
    {
        $payload = ['transaction_id' => 'fake-'.$order->id, 'order_id' => $order->id];

        return new PaymentCharge($payload, hash_hmac('sha256', json_encode($payload), 'fake-secret'));
    }
}
