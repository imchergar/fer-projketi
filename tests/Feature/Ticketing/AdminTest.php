<?php

namespace Tests\Feature\Ticketing;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Fiscalization\FiscalizationClientInterface;
use Modules\Ticketing\Services\Fiscalization\FiscalizationResult;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\Concerns\CreatesAdminUsers;
use Tests\TestCase;

/**
 * The admin dashboard is operator-only and deliberately not part of the
 * Sanctum-authenticated customer API - it's gated by HTTP Basic Auth
 * checked against a real CRM user's email/password and role (see
 * App\Http\Middleware\EnsureBasicAdminAuth, App\Enums\UserRole). Viewing
 * needs "support" or above; acting on an order needs "operator" or above
 * (App\Http\Middleware\EnsureMinimumRole, via modules/Ticketing/routes/admin.php).
 */
class AdminTest extends TestCase
{
    use CreatesAdminUsers, RefreshDatabase;

    public function test_admin_dashboard_requires_basic_auth(): void
    {
        $this->get('/admin/ticketing')->assertUnauthorized();
    }

    public function test_admin_dashboard_rejects_wrong_credentials(): void
    {
        $user = User::factory()->create(['role' => UserRole::Support, 'password' => bcrypt('password')]);

        $this->get('/admin/ticketing', [
            'PHP_AUTH_USER' => $user->email,
            'PHP_AUTH_PW' => 'wrong-password',
        ])->assertUnauthorized();
    }

    public function test_admin_dashboard_rejects_a_plain_customer_even_with_the_right_password(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::User))
            ->get('/admin/ticketing')
            ->assertUnauthorized();
    }

    public function test_admin_dashboard_accepts_a_support_user(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing')
            ->assertOk();
    }

    public function test_admin_orders_list_also_requires_basic_auth(): void
    {
        $this->get('/admin/ticketing/orders')->assertUnauthorized();
    }

    public function test_a_support_user_can_view_orders_but_not_cancel_one(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10, 'tickets_sold' => 0]);
        $order = app(TicketPurchaseService::class)->purchase(User::factory()->create(), $event, 3);

        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing/orders')
            ->assertOk();

        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->post("/admin/ticketing/orders/{$order->id}/cancel")
            ->assertForbidden();

        $this->assertSame(3, $event->fresh()->tickets_sold);
    }

    public function test_cancelling_an_order_releases_its_tickets_back_to_the_event(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10, 'tickets_sold' => 0]);
        $user = User::factory()->create();
        $order = app(TicketPurchaseService::class)->purchase($user, $event, 3);
        $this->assertSame(3, $event->fresh()->tickets_sold);

        $this->withServerVariables($this->basicAuthAs(UserRole::Operator))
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

        $this->withServerVariables($this->basicAuthAs(UserRole::Operator))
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

    public function test_a_master_can_create_an_event(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::Master))
            ->post('/admin/ticketing/events', $this->eventPayload())
            ->assertRedirect('/admin/ticketing')
            ->assertSessionHas('admin_status');

        $this->assertDatabaseHas('ticketing_events', ['name' => 'Novi koncert', 'capacity' => 50]);
    }

    public function test_roles_below_master_cannot_create_an_event_or_see_the_form(): void
    {
        foreach ([UserRole::Support, UserRole::Operator] as $role) {
            $auth = $this->basicAuthAs($role);

            $this->withServerVariables($auth)
                ->post('/admin/ticketing/events', $this->eventPayload())
                ->assertForbidden();

            $this->withServerVariables($auth)
                ->get('/admin/ticketing')
                ->assertOk()
                ->assertDontSee('Novi događaj');
        }

        $this->withServerVariables($this->basicAuthAs(UserRole::Master))
            ->get('/admin/ticketing')
            ->assertSee('Novi događaj');

        $this->assertSame(0, Event::count());
    }

    public function test_creating_an_event_requires_admin_auth_and_rejects_a_plain_user(): void
    {
        $this->post('/admin/ticketing/events', $this->eventPayload())->assertUnauthorized();

        $this->withServerVariables($this->basicAuthAs(UserRole::User))
            ->post('/admin/ticketing/events', $this->eventPayload())
            ->assertUnauthorized();

        $this->assertSame(0, Event::count());
    }

    public function test_an_event_in_the_past_is_rejected(): void
    {
        $this->withServerVariables($this->basicAuthAs(UserRole::Master))
            ->post('/admin/ticketing/events', [...$this->eventPayload(), 'starts_at' => now()->subDay()->toIso8601String()])
            ->assertSessionHasErrors('starts_at');

        $this->assertSame(0, Event::count());
    }

    /**
     * @return array<string, mixed>
     */
    private function eventPayload(): array
    {
        return [
            'name' => 'Novi koncert',
            'starts_at' => now()->addWeek()->toIso8601String(),
            'price' => 10,
            'capacity' => 50,
        ];
    }

    public function test_the_dashboard_does_not_run_a_query_per_event(): void
    {
        // Regression test: dashboard() used to call $event->orders()->get()
        // inside a map() over every event - one extra query per event
        // (N+1). Query count must stay flat as the number of events grows,
        // not scale with it.
        Event::factory()->count(3)->create();
        DB::enableQueryLog();

        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing')
            ->assertOk();

        $queriesFor3Events = count(DB::getQueryLog());
        DB::flushQueryLog();

        Event::factory()->count(12)->create();
        DB::flushQueryLog(); // the inserts above must not count toward the request below

        $this->withServerVariables($this->basicAuthAs(UserRole::Support))
            ->get('/admin/ticketing')
            ->assertOk();

        $queriesFor15Events = count(DB::getQueryLog());

        $this->assertSame($queriesFor3Events, $queriesFor15Events);
    }

    public function test_a_nonexistent_email_still_runs_a_password_check_to_avoid_leaking_timing(): void
    {
        // Regression test for a timing side-channel: before the fix, a
        // request for an email with no matching user returned instantly
        // (Hash::check was skipped entirely), while a request for a real
        // email always paid bcrypt's ~100ms+ cost - verified live, ~10ms
        // vs ~180ms consistently. That gap alone lets an attacker
        // enumerate which emails have CRM accounts without ever guessing
        // a password. Assert the check actually runs either way, not
        // just that both paths return 401.
        Hash::spy();

        $this->get('/admin/ticketing', [
            'PHP_AUTH_USER' => 'no-such-user@example.com',
            'PHP_AUTH_PW' => 'whatever',
        ])->assertUnauthorized();

        Hash::shouldHaveReceived('check')->once();
    }

    public function test_cancelling_twice_returns_the_tickets_only_once(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['capacity' => 10, 'tickets_sold' => 0]);
        $purchases = app(TicketPurchaseService::class);
        $order = $purchases->purchase(User::factory()->create(), $event, 3);
        $purchases->purchase(User::factory()->create(), $event, 2);
        $auth = $this->basicAuthAs(UserRole::Operator);

        foreach ([1, 2] as $click) {
            $this->withServerVariables($auth)
                ->post("/admin/ticketing/orders/{$order->id}/cancel")
                ->assertRedirect();
        }

        $this->assertSame(2, $event->fresh()->tickets_sold);
    }
}
