<?php

namespace Modules\Ticketing\Services\Fiscalization;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Ticketing\Models\Order;

/**
 * Stand-in for the real (slow, unreliable) fiscalization service.
 *
 * Besides being random, it also behaves like a well-built real-world API
 * would: it remembers, keyed by order id, every confirmation number it has
 * already issued. That means calling report() twice for the same order -
 * whether from a retried job, an overlapping worker, or a manual replay -
 * returns the original confirmation instead of creating a second fiscal
 * record. This is the same idempotency-key pattern real fiscalization/
 * payment providers expect the caller to use; here the mock enforces it
 * itself so the guarantee holds even if our own job-level guards failed.
 */
class RandomFiscalizationClient implements FiscalizationClientInterface
{
    public function report(Order $order): FiscalizationResult
    {
        $cacheKey = "fiscalization.confirmation.{$order->id}";

        if ($existing = Cache::get($cacheKey)) {
            return new FiscalizationResult($existing);
        }

        $outcome = fake()->randomElement([
            'success', 'success', 'success',
            'error', 'error',
            'slow',
        ]);

        match ($outcome) {
            'success', 'error' => usleep(random_int(100_000, 500_000)),
            // Occasionally the service just hangs. The queue job's own
            // timeout decides whether this attempt gets killed and retried.
            'slow' => sleep(random_int(3, 12)),
        };

        if ($outcome === 'error') {
            throw new FiscalizationException('Vanjski servis za fiskalizaciju je vratio grešku.');
        }

        $confirmationNumber = strtoupper(Str::random(10));

        Cache::put($cacheKey, $confirmationNumber, now()->addDay());

        return new FiscalizationResult($confirmationNumber);
    }
}
