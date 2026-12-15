<?php

namespace App\Providers;

use App\Modules\ProfileEnricherRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Bootstraps optional modules listed in config/modules.php.
 *
 * This class is the only "bridge" the core exposes to the outside world.
 * It never names a module directly - it just reads a config array and
 * registers whatever provider classes are listed there. Enabling a new
 * module (or disabling the Ticketing one) is a config/env change only;
 * nothing in app/ needs to be touched.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProfileEnricherRegistry::class);

        foreach (config('modules.providers', []) as $provider) {
            $this->app->register($provider);
        }
    }
}
