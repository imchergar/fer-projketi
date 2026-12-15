<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Fiscalization\FiscalizationClientInterface;
use Modules\Ticketing\Services\Fiscalization\FiscalizationResult;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\TestCase;

/**
 * The admin dashboard is operator-only and deliberately not part of the
 * Sanctum-authenticated customer API - it's gated by a separate HTTP Basic
 * Auth credential (admin/admin by default, see
 * App\Http\Middleware\EnsureBasicAdminAuth and config/admin.php).
 */
class AdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_requires_basic_auth(): void
    {
        $this->get('/admin/ticketing')->assertUnauthorized();
    }

    public function test_admin_dashboard_rejects_wrong_credentials(): void
    {
        $this->get('/admin/ticketing', [
            'PHP_AUTH_USER' => 'admin',
            'PHP_AUTH_PW' => 'wrong-password',
        ])->assertUnauthorized();
    }

    public function test_admin_dashboard_accepts_the_configured_credentials(): void
    {
        $this->withServerVariables([
            'PHP_AUTH_USER' => 'admin',
            'PHP_AUTH_PW' => 'admin',
        ])->get('/admin/ticketing')->assertOk();
    }

    public function test_admin_orders_list_also_requires_basic_auth(): void
    {
        $this->get('/admin/ticketing/orders')->assertUnauthorized();
    }

    public function test_cancelling_an_order_releases_its_tickets_back_to_the_event(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10, 'tickets_sold' => 0]);
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 3);
        $this->assertSame(3, $event->fresh()->tickets_sold);

        $this->withServerVariables(['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'admin'])
            ->post("/admin/ticketing/orders/{$order->id}/cancel")
            ->assertRedirect();

        $this->assertSame(0, $event->fresh()->tickets_sold);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_resending_fiscalization_dispatches_a_fresh_job(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 1);

        $this->withServerVariables(['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'admin'])
            ->post("/admin/ticketing/orders/{$order->id}/resend-fiscalization")
            ->assertRedirect();

        Queue::assertPushed(
            ReportOrderToFiscalizationJob::class,
            fn ($job) => $job->orderId === $order->id,
        );
    }

    public function test_resending_fiscalization_for_an_already_successful_order_does_not_report_it_twice(): void
    {
        // The admin "resend" button is safe to click on any order - the
        // job's own idempotency guard (not the admin controller) is what
        // actually prevents a duplicate fiscal report.
        Queue::fake(); // prevent the real mock client from running during purchase()
        $event = Event::factory()->create();
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 1);
        $order->update(['fiscalization_status' => FiscalizationStatus::Success, 'fiscalization_confirmation_number' => 'ORIGINAL']);

        $calls = 0;
        $this->app->bind(FiscalizationClientInterface::class, fn () => new class($calls) implements FiscalizationClientInterface
        {
            public function __construct(private int &$calls) {}

            public function report(Order $order): FiscalizationResult
            {
                $this->calls++;

                return new FiscalizationResult('SHOULD-NOT-HAPPEN');
            }
        });

        (new ReportOrderToFiscalizationJob($order->id))->handle(
            $this->app->make(FiscalizationClientInterface::class)
        );

        $this->assertSame(0, $calls);
        $this->assertSame('ORIGINAL', $order->fresh()->fiscalization_confirmation_number);
    }
}
