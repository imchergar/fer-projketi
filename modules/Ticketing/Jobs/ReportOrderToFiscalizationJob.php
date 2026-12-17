<?php

namespace Modules\Ticketing\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Fiscalization\FiscalizationClientInterface;
use Modules\Ticketing\Services\Fiscalization\FiscalizationException;
use Throwable;

/**
 * Reports a paid order to the (mocked) external fiscalization service.
 *
 * Runs on the queue so the customer's checkout request never waits on a
 * slow/unreliable third party. Failures retry a bounded number of times
 * with backoff; "never reported twice" is enforced at three independent
 * layers (belt and braces, since each guards a different failure mode):
 *
 *   1. ShouldBeUnique - while a job for this order is already queued or
 *      executing, a second dispatch for the same order is dropped.
 *   2. WithoutOverlapping middleware - if two workers somehow pick up the
 *      same order concurrently anyway, only one runs at a time.
 *   3. The status check at the top of handle() - the ultimate guard,
 *      independent of the queue: if an order is already marked "success"
 *      we return immediately without calling the external client again.
 */
class ReportOrderToFiscalizationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 3600;

    public int $tries;

    public int $timeout;

    public function __construct(
        public readonly int $orderId,
    ) {
        $this->tries = (int) config('ticketing.fiscalization.max_attempts', 5);
        $this->timeout = (int) config('ticketing.fiscalization.request_timeout_seconds', 8);
    }

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        // expiresAfter is not optional: when a worker is hard-killed mid-job
        // (exactly what happens when $timeout fires - see the
        // queue-worker restart policy note in docker-compose.yml), it dies
        // before it can release this lock. Without an expiry, that lock
        // sits in Redis forever and permanently blocks every future order
        // that happens to reuse the same numeric id after a reseed/reset -
        // found by hand when a freshly-seeded order #3 failed instantly
        // with zero attempts, long before any retry/backoff could apply.
        return [
            (new WithoutOverlapping((string) $this->orderId))
                ->expireAfter($this->timeout + 10),
        ];
    }

    public function backoff(): array
    {
        return config('ticketing.fiscalization.backoff_seconds', [5, 15, 30, 60, 120]);
    }

    public function handle(FiscalizationClientInterface $client): void
    {
        $order = Order::find($this->orderId);

        if (! $order || $order->fiscalization_status === FiscalizationStatus::Success) {
            return;
        }

        // Cancelled while it was still waiting in the queue (or between
        // retries): there is no sale left to report.
        if ($order->status === OrderStatus::Cancelled) {
            return;
        }

        $order->update(['fiscalization_status' => FiscalizationStatus::InProgress]);

        try {
            $result = $client->report($order);

            $order->update([
                'fiscalization_status' => FiscalizationStatus::Success,
                'fiscalization_confirmation_number' => $result->confirmationNumber,
                'fiscalization_attempts' => $order->fiscalization_attempts + 1,
                'fiscalized_at' => now(),
            ]);
        } catch (FiscalizationException $e) {
            $order->update([
                'fiscalization_status' => $this->attempts() >= $this->tries
                    ? FiscalizationStatus::Failed
                    : FiscalizationStatus::Pending,
                'fiscalization_attempts' => $order->fiscalization_attempts + 1,
            ]);

            throw $e; // let the queue worker retry per $tries/backoff()
        }
    }

    public function failed(?Throwable $exception): void
    {
        Order::whereKey($this->orderId)->update([
            'fiscalization_status' => FiscalizationStatus::Failed,
        ]);
    }
}
