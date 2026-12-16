<?php

return [
    // Table prefix used by every migration/model in this module. Namespacing
    // the module's own tables keeps the schema boundary between core and
    // module as explicit as the code boundary.
    'table_prefix' => 'ticketing_',

    'fiscalization' => [
        // How many times the job may attempt to report an order before
        // giving up and marking it "failed" for manual follow-up.
        'max_attempts' => 5,

        // Backoff (seconds) between retries - index 0 is the delay before
        // the 2nd attempt, etc. Last value repeats if attempts > entries.
        'backoff_seconds' => [5, 15, 30, 60, 120],

        // Hard ceiling on a single call to the external service. The mock
        // occasionally responds too slowly (one of the three required
        // outcomes from the brief); this bounds how long we let a worker
        // sit on one order before the queue kills the job and lets it
        // retry.
        'request_timeout_seconds' => 8,
    ],

    'payment' => [
        // Which payment gateway to charge cards through - either a short
        // name registered in PaymentGatewayFactory::DRIVERS (built-in:
        // "simulated"), or the fully-qualified class name of any class
        // implementing PaymentGatewayInterface. The purchase flow
        // (TicketPurchaseService, OrderController, ...) only ever depends
        // on that interface, so switching processors - or adding a brand
        // new one - is this one line, nothing else in the module changes.
        // See PaymentGatewayFactory and TicketingServiceProvider::register().
        'gateway' => env('TICKETING_PAYMENT_GATEWAY', 'simulated'),

        // Shared secret the simulated gateway signs payment payloads with,
        // and that PaymentVerifier uses to independently re-check them -
        // the same "shared secret" pattern real gateways use for signed
        // webhooks (e.g. Stripe's webhook signing secret). Never a real
        // credential; this never talks to a real processor. A different
        // gateway driver would read its own credentials from its own
        // config keys here instead (e.g. 'wspay' => ['shop_id' => ...]).
        'secret' => env('TICKETING_PAYMENT_SECRET', 'local-simulated-payment-secret-change-me'),
    ],
];
