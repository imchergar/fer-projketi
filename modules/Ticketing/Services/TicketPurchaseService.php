<?php

namespace Modules\Ticketing\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Exceptions\SoldOutException;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;

class TicketPurchaseService
{
    /**
     * Buy $quantity tickets for $event on behalf of $user.
     *
     * Overselling is prevented by a single conditional UPDATE
     * ("decrement capacity WHERE enough capacity remains") rather than an
     * application-level lock. That single SQL statement is atomic in both
     * MySQL and PostgreSQL: when two requests race, the database itself
     * serialises the two UPDATEs, so only one of them can see the capacity
     * check pass. This avoids explicit row locks (and the deadlock/timeout
     * risk they bring under heavy contention) while still being 100%
     * correct for any number of concurrent buyers.
     *
     * @throws SoldOutException when there aren't enough tickets left
     */
    public function purchase(User $user, Event $event, int $quantity): Order
    {
        return DB::transaction(function () use ($user, $event, $quantity) {
            $updated = DB::table('ticketing_events')
                ->where('id', $event->id)
                ->whereRaw('tickets_sold + ? <= capacity', [$quantity])
                ->increment('tickets_sold', $quantity);

            if ($updated === 0) {
                throw new SoldOutException;
            }

            $event->refresh();

            /** @var Order $order */
            $order = Order::create([
                'user_id' => $user->id,
                'event_id' => $event->id,
                'quantity' => $quantity,
                'total_price' => $event->price * $quantity,
                // Payment is simulated: an order only exists once "paid".
                'status' => OrderStatus::Paid,
                'fiscalization_status' => FiscalizationStatus::Pending,
                'fiscalization_attempts' => 0,
            ]);

            $tickets = collect(range(1, $quantity))->map(fn () => [
                'order_id' => $order->id,
                'event_id' => $event->id,
                'user_id' => $user->id,
                'code' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $order->tickets()->insert($tickets->all());

            // Dispatched after the transaction commits: if we dispatched
            // immediately, a fast queue worker could pick the job up and
            // try to load an order that - from its point of view, on a
            // separate DB connection - doesn't exist yet.
            ReportOrderToFiscalizationJob::dispatch($order->id)->afterCommit();

            return $order->load('tickets');
        });
    }
}
