<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\TestCase;

class ProfileEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_users_orders_and_tickets_appear_on_their_crm_profile(): void
    {
        Queue::fake();

        $event = Event::factory()->create(['name' => 'Konferencija 2027', 'capacity' => 10]);
        $user = User::factory()->create();

        app(TicketPurchaseService::class)->purchase($user, $event, 2);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/users/{$user->id}");

        $response->assertOk()
            ->assertJsonPath('data.modules.ticketing.orders.0.event', 'Konferencija 2027')
            ->assertJsonPath('data.modules.ticketing.orders.0.quantity', 2)
            ->assertJsonCount(2, 'data.modules.ticketing.tickets');
    }

    public function test_purchasing_dispatches_exactly_one_fiscalization_job_per_order(): void
    {
        Queue::fake();

        $event = Event::factory()->create(['capacity' => 10]);
        $user = User::factory()->create();

        $order = app(TicketPurchaseService::class)->purchase($user, $event, 3);

        Queue::assertPushed(ReportOrderToFiscalizationJob::class, 1);
        Queue::assertPushed(
            ReportOrderToFiscalizationJob::class,
            fn ($job) => $job->orderId === $order->id,
        );
    }
}
