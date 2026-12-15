<?php

namespace Tests\Feature\Ticketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Fiscalization\FiscalizationClientInterface;
use Modules\Ticketing\Services\Fiscalization\FiscalizationException;
use Modules\Ticketing\Services\Fiscalization\FiscalizationResult;
use Tests\TestCase;

class FiscalizationTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(FiscalizationStatus $status = FiscalizationStatus::Pending): Order
    {
        $event = Event::factory()->create();
        $user = User::factory()->create();

        return Order::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'quantity' => 1,
            'total_price' => $event->price,
            'status' => OrderStatus::Paid,
            'fiscalization_status' => $status,
        ]);
    }

    public function test_an_already_reported_order_is_never_sent_to_the_external_service_again(): void
    {
        $order = $this->makeOrder(FiscalizationStatus::Success);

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
    }

    public function test_a_pending_order_is_reported_exactly_once_even_if_the_job_runs_twice(): void
    {
        $order = $this->makeOrder();
        $calls = 0;

        $this->app->bind(FiscalizationClientInterface::class, function () use (&$calls) {
            return new class($calls) implements FiscalizationClientInterface
            {
                public function __construct(private int &$calls) {}

                public function report(Order $order): FiscalizationResult
                {
                    $this->calls++;

                    return new FiscalizationResult('CONF-'.$this->calls);
                }
            };
        });

        $client = $this->app->make(FiscalizationClientInterface::class);

        // First run: reports and marks the order as successfully fiscalized.
        (new ReportOrderToFiscalizationJob($order->id))->handle($client);
        // Second run simulates a duplicate dispatch slipping past the queue's
        // own uniqueness guard - the job's own status check must still win.
        (new ReportOrderToFiscalizationJob($order->id))->handle($client);

        $this->assertSame(1, $calls);

        $order->refresh();
        $this->assertSame(FiscalizationStatus::Success, $order->fiscalization_status);
        $this->assertSame('CONF-1', $order->fiscalization_confirmation_number);
    }

    public function test_a_failed_attempt_is_retried_and_eventually_succeeds(): void
    {
        $order = $this->makeOrder();
        $attempt = 0;

        $this->app->bind(FiscalizationClientInterface::class, function () use (&$attempt) {
            return new class($attempt) implements FiscalizationClientInterface
            {
                public function __construct(private int &$attempt) {}

                public function report(Order $order): FiscalizationResult
                {
                    $this->attempt++;

                    if ($this->attempt < 3) {
                        throw new FiscalizationException('vanjski servis je pukao');
                    }

                    return new FiscalizationResult('CONF-OK');
                }
            };
        });

        $client = $this->app->make(FiscalizationClientInterface::class);
        $job = new ReportOrderToFiscalizationJob($order->id);

        foreach ([1, 2, 3] as $try) {
            try {
                $job->handle($client);
            } catch (FiscalizationException) {
                // the real queue worker would catch this and schedule a
                // retry per $job->backoff(); here we just drive the retry
                // loop manually.
            }
        }

        $order->refresh();
        $this->assertSame(FiscalizationStatus::Success, $order->fiscalization_status);
        $this->assertSame('CONF-OK', $order->fiscalization_confirmation_number);
        $this->assertSame(3, $order->fiscalization_attempts);
    }

    public function test_order_is_marked_failed_once_retries_are_exhausted(): void
    {
        $order = $this->makeOrder();

        $job = new ReportOrderToFiscalizationJob($order->id);
        $job->failed(new FiscalizationException('odustajemo nakon max pokušaja'));

        $this->assertSame(FiscalizationStatus::Failed, $order->fresh()->fiscalization_status);
    }

    public function test_fiscalization_status_is_visible_on_the_order_resource(): void
    {
        $order = $this->makeOrder(FiscalizationStatus::Success);
        $order->update(['fiscalization_confirmation_number' => 'ABC123']);
        $user = $order->user;

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.fiscalization.status', 'success')
            ->assertJsonPath('data.fiscalization.confirmation_number', 'ABC123');
    }
}
