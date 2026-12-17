<?php

namespace App\Providers;

use App\Modules\ModuleManifest;
use App\Modules\ProfileEnricherRegistry;
use App\Modules\UserDeletionGuardRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Bootstraps every enabled module found under modules/ (see ModuleManifest).
 *
 * This class is the only "bridge" the core exposes to the outside world.
 * It never names a module directly - it discovers whatever modules/*
 * directories ship a module.php and registers the provider each one
 * names. Dropping in a 2nd, 3rd, or Nth module never touches this file.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProfileEnricherRegistry::class);
        $this->app->singleton(UserDeletionGuardRegistry::class);

        foreach (ModuleManifest::enabled() as $module) {
            $this->app->register($module->provider);
        }
    }
}
