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
        // occasionally responds "presporo" (too slow); this bounds how long
        // we let a worker sit on one order before the queue kills the job
        // and lets it retry.
        'request_timeout_seconds' => 8,
    ],
];
