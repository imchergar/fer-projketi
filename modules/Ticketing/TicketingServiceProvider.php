<?php

namespace Modules\Ticketing;

use App\Models\User;
use App\Modules\ProfileEnricherRegistry;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Ticketing\Enrichers\TicketingProfileEnricher;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Fiscalization\FiscalizationClientInterface;
use Modules\Ticketing\Services\Fiscalization\RandomFiscalizationClient;
use Modules\Ticketing\Services\Payment\PaymentGatewayInterface;
use Modules\Ticketing\Services\Payment\PaymentVerifier;
use Modules\Ticketing\Services\Payment\SimulatedPaymentGateway;

/**
 * Entry point of the Ticketing module. Everything the module needs to
 * plug itself into the running app happens here: its config, migrations,
 * routes, container bindings, and its one hook into the core (the profile
 * enricher). Nothing outside modules/Ticketing knows this class exists -
 * it's named only in this module's own module.php, discovered generically
 * by App\Modules\ModuleManifest.
 */
class TicketingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/ticketing.php', 'ticketing');

        $this->app->bind(FiscalizationClientInterface::class, RandomFiscalizationClient::class);

        $this->app->bind(PaymentGatewayInterface::class, fn ($app) => new SimulatedPaymentGateway(
            $app['config']->get('ticketing.payment.secret'),
        ));
        $this->app->singleton(PaymentVerifier::class, fn ($app) => new PaymentVerifier(
            $app['config']->get('ticketing.payment.secret'),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'ticketing');

        Route::middleware('api')->prefix('api')->group(__DIR__.'/routes/api.php');

        // Operator dashboard - HTTP Basic Auth (admin.basic), not Sanctum.
        Route::middleware(['web', 'admin.basic'])->prefix('admin/ticketing')->group(__DIR__.'/routes/admin.php');

        // Attach a relation to the core User model from the outside -
        // the core class itself is never edited to know about Orders.
        User::resolveRelationUsing(
            'ticketingOrders',
            fn (User $user) => $user->hasMany(Order::class, 'user_id'),
        );

        $this->app->make(ProfileEnricherRegistry::class)
            ->register(new TicketingProfileEnricher);
    }
}
