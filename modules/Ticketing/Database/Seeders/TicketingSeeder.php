<?php

namespace Modules\Ticketing\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Services\TicketPurchaseService;

class TicketingSeeder extends Seeder
{
    /**
     * A believable, named set of public events - this is what a visitor
     * sees on the public events page, plus a couple of edge cases kept
     * around for quick manual testing: one almost sold out (easy to
     * trigger "sold out" by hand) and one huge-capacity event reserved for
     * scripts/load-test.sh.
     */
    public function run(): void
    {
        $events = [
            ['name' => 'Ljetni Glazbeni Festival 2027', 'price' => 45, 'capacity' => 2000, 'starts_at' => now()->addMonths(4)],
            ['name' => 'Stand-up Comedy Night: Zagreb', 'price' => 18, 'capacity' => 150, 'starts_at' => now()->addWeeks(2)],
            ['name' => 'Rock koncert: Povratak legendi', 'price' => 32.5, 'capacity' => 800, 'starts_at' => now()->addMonths(2)],
            ['name' => 'Jazz večer u Lapidariju', 'price' => 22, 'capacity' => 90, 'starts_at' => now()->addWeeks(6)],
            ['name' => 'Sajam knjiga i stripova', 'price' => 5, 'capacity' => 500, 'starts_at' => now()->addMonth()],
            ['name' => 'Tech konferencija: PHP & Laravel Dan', 'price' => 60, 'capacity' => 300, 'starts_at' => now()->addMonths(3)],
            ['name' => 'Kazališna predstava: Hamlet', 'price' => 15, 'capacity' => 200, 'starts_at' => now()->addWeeks(3)],
            ['name' => 'Novogodišnji koncert na Trgu', 'price' => 0, 'capacity' => 5000, 'starts_at' => now()->addMonths(5)],
        ];

        foreach ($events as $event) {
            Event::factory()->create([
                ...$event,
                'description' => 'Demo događaj generiran seederom radi javnog prikaza i testiranja kupnje ulaznica.',
                'tickets_sold' => 0,
            ]);
        }

        $almostSoldOut = Event::factory()->soldOutExceptOne()->create([
            'name' => 'Almost Sold Out Concert',
        ]);

        Event::factory()->create([
            'name' => 'Koncert — RASPRODANO',
            'capacity' => 50,
            'tickets_sold' => 50,
        ]);

        // Large, fixed-capacity event for scripts/load-test.sh to hammer -
        // big enough that a 10k-buyer run exercises real contention
        // without trivially selling out on the first handful of requests.
        Event::factory()->create([
            'name' => 'Load Test Arena',
            'description' => 'Rezervirano za scripts/load-test.sh - ne mijenjaj kapacitet ručno.',
            'price' => 1,
            'capacity' => 5000,
            'tickets_sold' => 0,
        ]);

        $demoUser = User::where('email', 'demo@example.com')->first();

        if ($demoUser) {
            app(TicketPurchaseService::class)->purchase($demoUser, $almostSoldOut->refresh(), 1);
        }
    }
}
