<?php

namespace Modules\Ticketing\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Services\TicketPurchaseService;

class TicketingSeeder extends Seeder
{
    public function run(): void
    {
        $almostSoldOut = Event::factory()->soldOutExceptOne()->create([
            'name' => 'Almost Sold Out Concert',
        ]);

        Event::factory()->count(4)->create();

        $demoUser = User::where('email', 'demo@example.com')->first();

        if ($demoUser) {
            app(TicketPurchaseService::class)->purchase($demoUser, $almostSoldOut->refresh(), 1);
        }
    }
}
