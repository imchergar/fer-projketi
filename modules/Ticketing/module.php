<?php

use Modules\Ticketing\Database\Seeders\TicketingSeeder;
use Modules\Ticketing\TicketingServiceProvider;

// This module announcing itself to App\Modules\ModuleManifest - the core
// discovers this file by scanning modules/*/module.php, it is never told
// "Ticketing" exists anywhere in app/. Everything a module needs to be
// found, toggled, and booted lives in this one file.

return [
    'name' => 'Ticketing',
    'provider' => TicketingServiceProvider::class,
    'seeder' => TicketingSeeder::class,
    'enabled' => env('TICKETING_MODULE_ENABLED', true),
];
