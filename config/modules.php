<?php

use Modules\Ticketing\Database\Seeders\TicketingSeeder;
use Modules\Ticketing\TicketingServiceProvider;

// Single place that turns modules on/off and wires their service providers
// into the app. Core code (app/) never references a module class directly -
// it only reads this array through App\Providers\ModuleServiceProvider.
//
// To add a brand new module: drop it under modules/<Name>, give it a
// ServiceProvider, and add one line below. No core file changes needed.

return [
    'providers' => array_values(array_filter([
        env('TICKETING_MODULE_ENABLED', true)
            ? TicketingServiceProvider::class
            : null,
    ])),

    // Read by database/seeders/DatabaseSeeder.php so demo data for a module
    // can be seeded without the core seeder ever naming that module.
    'seeders' => array_values(array_filter([
        env('TICKETING_MODULE_ENABLED', true)
            ? TicketingSeeder::class
            : null,
    ])),
];
