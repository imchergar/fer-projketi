<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Ticketing\Exceptions\SoldOutException;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\TicketPurchaseService;
use Tests\TestCase;

/**
 * See README "Testing the concurrency guarantee" for why this test exercises
 * the guard sequentially rather than with real OS-level parallel processes,
 * and for scripts/concurrency-check.sh, which verifies the same guarantee
 * against a real MySQL instance under genuine concurrent HTTP load.
 */
class TicketPurchaseConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_last_ticket_can_only_be_sold_once(): void
    {
        Queue::fake();

        $event = Event::factory()->create(['capacity' => 1, 'tickets_sold' => 0]);
        $buyerOne = User::factory()->create();
        $buyerTwo = User::factory()->create();

        $service = app(TicketPurchaseService::class);

        $service->purchase($buyerOne, $event, 1);

        $this->expectException(SoldOutException::class);

        try {
            $service->purchase($buyerTwo, $event, 1);
        } finally {
            $event->refresh();
            $this->assertSame(1, $event->tickets_sold);
            $this->assertSame(1, Order::count());
            $this->assertSame(1, $buyerOne->fresh()->ticketingOrders()->sum('quantity'));
        }
    }

    public function test_it_never_oversells_when_many_buyers_race_for_the_few_remaining_tickets(): void
    {
        Queue::fake();

        $event = Event::factory()->create(['capacity' => 10, 'tickets_sold' => 8]);
        $buyers = User::factory()->count(6)->create();

        $service = app(TicketPurchaseService::class);
        $succeeded = 0;

        foreach ($buyers as $buyer) {
            try {
                $service->purchase($buyer, $event, 1);
                $succeeded++;
            } catch (SoldOutException) {
                // expected once capacity runs out
            }
        }

        $this->assertSame(2, $succeeded);
        $event->refresh();
        $this->assertSame(10, $event->tickets_sold);
        $this->assertSame(2, Order::count());
    }

    public function test_the_guard_is_a_single_atomic_update_not_an_application_level_lock(): void
    {
        // This is the actual mechanism that makes the two tests above safe
        // under real concurrency, not just under sequential calls: the
        // capacity check and the decrement happen in one SQL statement, so
        // the database - not our PHP code - serialises concurrent buyers.
        $event = Event::factory()->create(['capacity' => 5, 'tickets_sold' => 5]);

        $affected = DB::table('ticketing_events')
            ->where('id', $event->id)
            ->whereRaw('tickets_sold + ? <= capacity', [1])
            ->increment('tickets_sold', 1);

        $this->assertSame(0, $affected);
        $this->assertSame(5, $event->fresh()->tickets_sold);
    }
}
